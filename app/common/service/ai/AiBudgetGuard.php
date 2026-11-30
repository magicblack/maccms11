<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\Clock;
use RedisException;
use think\Cache;
use think\cache\Driver;

/**
 * AI 调用的三重上限（阶段 16「AI 与数据分析」计划任务包 16C，v11 取舍 2：
 * 「AI 调用一律走队列 + 三重上限：单次超时、单次输出 token 上限、按日的
 * 调用次数与花费上限。任一上限触发即停并记录原因——AI 接口是唯一『一个
 * 循环 bug 就能烧掉真金白银』的依赖」）。
 *
 * - **单次超时**：不是本类职责——`config.ai.timeout_seconds` 由
 *   `AiJobService`/`AiClient` 直接读取并喂给出站传输层，本类不介入（超时
 *   本身是"这一次调用最多等多久"，不需要跨调用共享状态）。
 * - **单次输出 token 上限**：`clampOutputTokens()`，钳制式——调用方请求的
 *   期望值超过配置上限时被压到上限，不是拒绝式。
 * - **按日调用次数上限**：`assertDailyCallBudget()`，拒绝式——达到上限
 *   `AiJobService::enqueue()` 直接 429 `ai_daily_quota_exceeded`，不入队。
 * - **按日花费上限**：`hasSpendBudgetRemaining()`/`recordSpend()`，
 *   停止式——由 `app\common\job\Ai\TaskJob`（经 `AiJobService::deliver()`）
 *   在真正调用驱动前检查，已经达标则不发起这次调用，把任务标记失败并
 *   记录明确原因，不是拒绝新任务入队（花费只有调用完成后才知道确切
 *   数字，只能在下一次调用前拦）。
 *
 * **原子计数**：两个计数器都用单条 Lua 脚本 `INCR`/`INCRBY` + 首次命中时
 * `EXPIRE`（同 `app\common\service\social\SocialRateLimiter`/
 * `app\common\service\openapi\OpenApiQuotaService` 的既定范式——Redis
 * 单线程执行单条命令/脚本天然原子，不是"先 GET 判断再 SET"的非原子读改
 * 写，并发下不会超发）。本类不复用 `SocialRateLimiter`——它只暴露
 * "INCR by 1"，花费计数需要"INCR by N"，按该类文档「这几处不抽公共基类
 * 的理由——诉求可能分叉」的既定口径，各自独立维护同款脚本。
 *
 * **两个上限不允许配置为 0＝不限**（`ConfigService::SCOPES['ai']` 的
 * `daily_call_limit`/`daily_spend_limit_cents` 均 `min=>1`）——与
 * `open_app.daily_quota` 等其它按天配额字段"0＝不限"的既定惯例不同，
 * 是本包刻意的取舍：这两个字段是"防止一次循环 bug 烧钱"的最后防线，
 * 不应该存在一个可以把它整体关掉的开关。
 *
 * **日界定义**：按站点进程时区（Asia/Shanghai）的自然日，`Clock::now()`
 * 可注入，测试可精确控制跨日行为，不依赖真实 `sleep()`（同
 * `OpenApiQuotaService` 既定口径）。
 */
final class AiBudgetGuard
{
    private const CALL_KEY_PREFIX  = 'ai_budget:calls:';
    private const SPEND_KEY_PREFIX = 'ai_budget:spend_cents:';

    /** 计数 key 的 TTL（秒）：2 天，同 `OpenApiQuotaService::QUOTA_KEY_TTL` 既定口径。 */
    private const KEY_TTL = 172800;

    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    private const INCRBY_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCRBY', KEYS[1], ARGV[2])
        if count == tonumber(ARGV[2]) then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Clock $clock,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 单次输出 token 上限（钳制式）：`$requested` 超过
     * `config.ai.max_output_tokens` 时被压到该上限；不足 1 时钳到 1
     * （0/负数没有意义，且部分服务商拒绝 `max_tokens<=0` 的请求）。
     */
    public function clampOutputTokens(int $requested, string $scope = 'ai'): int
    {
        $cfg = $this->configService->get($scope);
        // theme_ai 的键名是 max_tokens（v10 configthemeai 口径，）；ai_content 两个键都有，照 v10 取设置页上的
        // max_tokens；其余 scope 为 max_output_tokens。
        $cap = (int) ($scope === 'ai_content' ? $cfg['max_tokens'] : ($cfg['max_output_tokens'] ?? $cfg['max_tokens'] ?? 1));

        return max(1, min($requested, $cap));
    }

    /**
     * 按输出 token 数与 `config.ai.cost_per_1k_output_tokens_cents` 折算
     * 本次调用的花费（分），向上取整——宁可多计一点，不要因为四舍五入
     * 少计导致花费上限形同虚设。
     */
    public function costForOutputTokens(int $outputTokens, string $scope = 'ai'): int
    {
        $ratePerThousand = (int) $this->configService->get($scope)['cost_per_1k_output_tokens_cents'];
        if ($outputTokens <= 0 || $ratePerThousand <= 0) {
            return 0;
        }

        return (int) ceil($outputTokens * $ratePerThousand / 1000);
    }

    /**
     * 按日调用次数上限（拒绝式，`AiJobService::enqueue()` 入队前调用）。
     * INCR 后比较，本次尝试仍计入当日计数（同 `OpenApiQuotaService` 既定
     * 口径），因此上限值本身要按"含被拒绝的这一次"理解。
     *
     * @throws ApiException ai_daily_quota_exceeded（429）
     */
    public function assertDailyCallBudget(string $scope = 'ai'): void
    {
        $limit = (int) $this->configService->get($scope)['daily_call_limit'];
        $count = $this->increment(self::CALL_KEY_PREFIX . $scope . ':' . $this->today(), 1);

        if ($count > $limit) {
            throw new ApiException(ErrorCode::AiDailyQuotaExceeded);
        }
    }

    /**
     * 按日花费上限是否仍有余量（停止式，`AiJobService::deliver()` 在
     * 真正调用驱动前检查，只读不计数）。
     */
    public function hasSpendBudgetRemaining(string $scope = 'ai'): bool
    {
        $limit = (int) $this->configService->get($scope)['daily_spend_limit_cents'];
        $spent = $this->peek(self::SPEND_KEY_PREFIX . $scope . ':' . $this->today());

        return $spent < $limit;
    }

    /** 累加当日已花费（分），调用成功后由 `AiJobService::deliver()` 调用。 */
    public function recordSpend(int $costCents, string $scope = 'ai'): void
    {
        if ($costCents <= 0) {
            return;
        }

        $this->increment(self::SPEND_KEY_PREFIX . $scope . ':' . $this->today(), $costCents);
    }

    private function increment(string $key, int $by): int
    {
        try {
            $store       = $this->store();
            $prefixedKey = $store->getCacheKey($key);
            $script      = $by === 1 ? self::INCR_FIXED_WINDOW_LUA : self::INCRBY_FIXED_WINDOW_LUA;

            return RawRedis::run($store, function (\Redis $handler) use ($script, $prefixedKey, $by): int {
                $count = $handler->eval($script, [$prefixedKey, (string) self::KEY_TTL, (string) $by], 1);
                if ($count === false) {
                    throw new RedisCommandException('AI 预算计数失败');
                }

                return (int) $count;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    private function peek(string $key): int
    {
        try {
            $store       = $this->store();
            $prefixedKey = $store->getCacheKey($key);

            return RawRedis::run($store, function (\Redis $handler) use ($prefixedKey): int {
                $handler->clearLastError();
                $value = $handler->get($prefixedKey);
                if ($value === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('AI 预算读取失败');
                }

                return $value === false ? 0 : (int) $value;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }

    /** 当前进程时区（Asia/Shanghai）下 `Clock::now()` 对应的日历日，`Ymd` 形式。 */
    private function today(): string
    {
        return date('Ymd', (int) $this->clock->now());
    }
}
