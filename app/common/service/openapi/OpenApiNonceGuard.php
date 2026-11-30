<?php

declare(strict_types=1);

namespace app\common\service\openapi;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use RedisException;
use think\facade\Cache;

/**
 * nonce 一次性消费（阶段 15「API 平台」计划任务包 15B，v11 取舍 1）：
 * 「时间戳偏差窗口 5 分钟，nonce 存 Valkey 带同等 TTL 且一次性消费——三者
 * 缺一就挡不住重放」。
 *
 * 用 Valkey `SET key value NX EX ttl` 一步到位「不存在则写入并返回成功，
 * 已存在则什么都不做并返回失败」，同 `app\common\service\search\
 * MeiliOperationLock::acquire()` 既有写法——**不能**写成「先 `EXISTS`/`GET`
 * 判断、再 `SET`」这种两步：两个并发请求可能都在第一步读到"不存在"，都
 * 进入第二步各自写入，于是同一个 nonce 被消费了两次，这正是 nonce 机制
 * 要挡住的重放场景本身。`SET ... NX` 的「判断是否存在」与「写入」是
 * Redis/Valkey 单线程执行模型下的同一条原子命令，不存在这个竞态窗口。
 *
 * key 按 `app_key` 隔离（`openapi:nonce:<app_key>:<nonce>`）：不同第三方
 * 应用各自选择自己的 nonce 空间，互不冲突，也避免一个应用的 nonce 撞上
 * 另一个应用同名 nonce 时被误判为重放。
 *
 * TTL 与时间戳窗口相同（`OpenApiAuthMiddleware::TIMESTAMP_WINDOW_SECONDS`）：
 * 超过这个窗口的时间戳本来就会被单独的时间窗校验拒绝，nonce 记录留更久
 * 没有实际防护收益，只会让 Valkey 里堆积用不上的 key。
 */
final class OpenApiNonceGuard
{
    private function key(string $appKey, string $nonce): string
    {
        return 'openapi:nonce:' . $appKey . ':' . $nonce;
    }

    /**
     * 尝试消费一个 nonce。返回 `true` 表示这是第一次出现、消费成功；
     * 返回 `false` 表示该 nonce 在 TTL 内已经被消费过（重放）。
     */
    public function consume(string $appKey, string $nonce, int $ttlSeconds): bool
    {
        try {
            $store   = Cache::store('redis');
            $fullKey = $store->getCacheKey($this->key($appKey, $nonce));

            return RawRedis::run($store, function (\Redis $handler) use ($fullKey, $ttlSeconds): bool {
                $handler->clearLastError();
                $acquired = $handler->set($fullKey, '1', ['NX', 'EX' => $ttlSeconds]);
                if ($acquired === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('开放平台 nonce 消费失败');
                }

                return $acquired;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }
}
