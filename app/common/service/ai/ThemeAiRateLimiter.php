<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\Clock;
use RedisException;
use think\Cache;
use think\cache\Driver;

/**
 * 主题 AI 的每管理员固定窗口限流：
 *
 * - **5 次/分钟、50 次/小时**（`v10 application/common/util/VodAiCover.php`
 *   `consumeGenerateRateLimit` 的既有数值，按管理员 id 计数）；
 * - **路径 A 的 `generate-design`、`detect` 与 #27 的 `gen-image` 共用
 *   同一个计数桶**（v10 三者共用 `consumeGenerateRateLimit`，迁移后结果
 *   必须一致——本类只按 adminId 计数，不区分调用入口，"共用"是结构性的：
 *   调用方都调 `consume($adminId)`，不传入口标识）；
 * - 路径 B（整包产线）v10 **没有**限流，v11 首版也不加（issue 口径；
 *   如要加必须做成默认关闭的可选配置）。
 *
 * 计数语义**与 v10 一致**（`consumeGenerateRateLimit`：先读两个桶，任一已
 * 达上限就返回 false 且**不自增**；只有放行时才对两个桶各 +1）。被拒的
 * 请求不占用配额：分钟桶满时继续点按钮不会把小时桶一起耗光。
 *
 * "读-比较-自增"在**同一条 Lua 脚本**里完成（v10 是 `Cache::get`/`set` 两步，
 * 并发下会超发；v11 多节点并发更常见，必须原子）：Valkey 单线程串行执行
 * 脚本，并发下既不会超发也不需要"INCR 超限再 DECR 回退"那种有窗口的补偿。
 * 两个桶的键用同一个 hash tag（`{admin<id>}`），脚本一次 EVAL 访问两个键，
 * 在集群模式下也落在同一个 slot。
 *
 * 窗口按绝对时间对齐（`floor(now/60)`、`floor(now/3600)`，同 v10）。超限抛
 * 429 `too_many_requests`，`Retry-After` 是**所在窗口的真实剩余秒数**
 * （`窗口秒数 - now % 窗口秒数`，由触发拒绝的那个桶决定）。Valkey 故障
 * （不可达、读超时、键类型被污染）按 `ErrorCode::DependencyUnavailable`
 * （503 + Retry-After）处理——限流是防"一个循环 bug 烧钱/打爆上游"的
 * 最后防线，故障时宁可拒绝也不放行（同 `AiBudgetGuard::increment()`
 * 的既定取舍）。
 */
final class ThemeAiRateLimiter
{
    private const MINUTE_LIMIT  = 5;
    private const HOUR_LIMIT    = 50;
    private const MINUTE_WINDOW = 60;
    private const HOUR_WINDOW   = 3600;

    /** 键 TTL 只用于回收（桶按时间分段，过期不影响计数语义）；同 v10 的 70/3700 多留 10 秒余量。 */
    private const TTL_SLACK = 10;

    private const KEY_PREFIX = 'theme_ai_rl:';

    /** 返回 0=放行（两个桶都已 +1）、1=分钟桶已满、2=小时桶已满；拒绝时不写任何键。 */
    private const CONSUME_LUA = <<<'LUA'
        local m = tonumber(redis.call('GET', KEYS[1])) or 0
        if m >= tonumber(ARGV[1]) then
            return 1
        end
        local h = tonumber(redis.call('GET', KEYS[2])) or 0
        if h >= tonumber(ARGV[2]) then
            return 2
        end
        if redis.call('INCR', KEYS[1]) == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[3])
        end
        if redis.call('INCR', KEYS[2]) == 1 then
            redis.call('EXPIRE', KEYS[2], ARGV[4])
        end
        return 0
        LUA;

    public function __construct(
        private readonly Cache $cache,
        private readonly Clock $clock,
    ) {
    }

    /**
     * 消耗一次配额（先读后增，放行才计数，被拒的请求不占配额，同 v10）。
     *
     * @throws ApiException too_many_requests（429，分钟或小时桶已满，
     *                      Retry-After 为该窗口剩余秒数）、
     *                      dependency_unavailable（Valkey 故障）
     */
    public function consume(int $adminId): void
    {
        // v10 `VodAiCover::consumeGenerateRateLimit`：`adminId<=0` 直接拒绝
        // （未识别管理员不得借 0 号桶放行， 补入）。
        if ($adminId <= 0) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::MINUTE_WINDOW]);
        }

        $now       = (int) floor($this->clock->now());
        $minuteKey = $this->key('m', $adminId, intdiv($now, self::MINUTE_WINDOW));
        $hourKey   = $this->key('h', $adminId, intdiv($now, self::HOUR_WINDOW));

        try {
            $store = $this->store();
            $keys  = [$store->getCacheKey($minuteKey), $store->getCacheKey($hourKey)];
            $args  = [
                (string) self::MINUTE_LIMIT,
                (string) self::HOUR_LIMIT,
                (string) (self::MINUTE_WINDOW + self::TTL_SLACK),
                (string) (self::HOUR_WINDOW + self::TTL_SLACK),
            ];
            $script  = self::CONSUME_LUA;
            $verdict = RawRedis::run($store, function (\Redis $handler) use ($script, $keys, $args): int {
                $result = $handler->eval($script, [...$keys, ...$args], 2);
                if ($result === false) {
                    throw new RedisCommandException('主题 AI 限流计数失败');
                }

                return (int) $result;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        if ($verdict === 1) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::remaining($now, self::MINUTE_WINDOW)]);
        }
        if ($verdict === 2) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::remaining($now, self::HOUR_WINDOW)]);
        }
    }

    /**
     * 只读当前计数（供测试与 PR B 的诊断输出用，不消耗配额）。
     *
     * @return array{minute: int, hour: int}
     */
    public function peek(int $adminId): array
    {
        $now = (int) floor($this->clock->now());

        return [
            'minute' => $this->peekKey($this->key('m', $adminId, intdiv($now, self::MINUTE_WINDOW))),
            'hour'   => $this->peekKey($this->key('h', $adminId, intdiv($now, self::HOUR_WINDOW))),
        ];
    }

    private function key(string $bucket, int $adminId, int $windowIndex): string
    {
        return self::KEY_PREFIX . '{admin' . $adminId . '}:' . $bucket . ':' . $windowIndex;
    }

    /** 窗口剩余秒数（1..窗口秒数）：窗口刚好在 now 开始时是整窗口，最后一秒是 1。 */
    private static function remaining(int $now, int $windowSeconds): int
    {
        return $windowSeconds - $now % $windowSeconds;
    }

    private function peekKey(string $key): int
    {
        try {
            $store       = $this->store();
            $prefixedKey = $store->getCacheKey($key);

            return RawRedis::run($store, function (\Redis $handler) use ($prefixedKey): int {
                $handler->clearLastError();
                $value = $handler->get($prefixedKey);
                if ($value === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('主题 AI 限流读取失败');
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
}
