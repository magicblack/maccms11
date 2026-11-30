<?php

declare(strict_types=1);

namespace app\common\service\storage;

use app\common\service\database\ObjectStorageErrorClassifier;
use think\facade\Log;
use Throwable;

/**
 * 对象存储读写失败时的「请求内耐久重试」。
 *
 * 背景：主题设计草稿的 `draft.json` 读写与模板包版本写入直接落在共享 `s3`
 * 盘上，远程 AWS 的单次 `PutObject`/`GetObject` 可能瞬时失败（连接重置、
 * cURL 28 低速/超时、`RequestTimeout`、5xx、限流），而这两条业务路径此前
 * 没有任何应用层重试——一次抖动就把 500 抛给站长；`preset` 物化是串行 N
 * 次对象操作，失败概率随文件数放大。
 *
 * 本类只对 {@see ObjectStorageErrorClassifier} 判定为可恢复的错误重试
 * （指数退避 + 抖动）；不可恢复错误（鉴权失败、桶不存在等 4xx 业务拒绝）
 * 立即原样抛出，不浪费请求时间。
 *
 * **有界**：从第一次尝试起按墙钟计 `REQUEST_BUDGET_SECONDS`，超过即抛
 * 最后一次异常。`docker/common/php/php.ini` 的 `max_execution_time=300`
 * 在 Unix 下只计 CPU 时间、I/O 等待期间不计，真正先到的硬闸是 FPM 的
 * `request_terminate_timeout=300s`；240s 自限给收尾（写审计、出响应）留
 * 60s。无界重试会把 worker 与请求一起挂死，效果反而更差。
 *
 * 调用方必须保证被包住的闭包**幂等**（覆盖写同一个 key、同一版本号）。
 */
final class ObjectWriteRetrier
{
    /** 单次请求内的重试预算（秒），比 FPM 的 300s 早 60s 收尾。 */
    public const REQUEST_BUDGET_SECONDS = 240;

    private const BASE_DELAY_MILLISECONDS = 200;
    private const MAX_DELAY_MILLISECONDS  = 5000;

    /** 抖动上限（相对退避时长）：避免多个 worker 在同一时刻一起重试打爆远端。 */
    private const JITTER_RATIO = 0.2;

    public function __construct(private readonly float $budgetSeconds = self::REQUEST_BUDGET_SECONDS)
    {
    }

    /**
     * @param callable(): mixed $operation
     */
    public function run(callable $operation): mixed
    {
        // 重试是纯 I/O 等待，不该被脚本级 CPU 时限中途掐断；墙钟预算由本类自管。
        @set_time_limit(0);

        $startedAt = microtime(true);
        $attempt   = 0;

        while (true) {
            ++$attempt;

            try {
                return $operation();
            } catch (Throwable $e) {
                if (ObjectStorageErrorClassifier::classify($e) === null) {
                    throw $e;
                }

                $delayMilliseconds = self::delayMilliseconds($attempt);
                $elapsed           = microtime(true) - $startedAt;
                if ($elapsed + $delayMilliseconds / 1000 >= $this->budgetSeconds) {
                    // 预算用完：把最后一次抖动原样抛给调用方（响应里是可重试错误，不是数据损坏）。
                    throw $e;
                }

                Log::warning(sprintf(
                    '对象存储抖动，第 %d 次尝试失败，%d ms 后重试：%s',
                    $attempt,
                    $delayMilliseconds,
                    $e->getMessage(),
                ));
                usleep($delayMilliseconds * 1000);
            }
        }
    }

    /** 指数退避 200ms、400ms、800ms…上限 5s，再叠加上限 20% 的随机抖动。 */
    private static function delayMilliseconds(int $attempt): int
    {
        $base   = min(self::MAX_DELAY_MILLISECONDS, self::BASE_DELAY_MILLISECONDS * 2 ** ($attempt - 1));
        $jitter = (int) round($base * self::JITTER_RATIO * (mt_rand(0, 100) / 100));

        return $base + $jitter;
    }
}
