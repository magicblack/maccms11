<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\Clock;
use RedisException;
use think\Cache;

/**
 * AI 短视频后台接口的频率限制，照 v10 `addons/mpt/service/Safety.php::consumeRateLimit()` / `consumeIpRateLimit()`：
 * 每个动作独立计数，分钟桶 + 小时桶，先读后增、被拒的请求不占配额。v10 存在 `runtime/` 文件缓存里，这里放 Valkey（无状态），写法同 `ThemeAiRateLimiter`。
 *
 * 动作与额度照 v10 `controller/Api.php`（重试与提交共用 `submit` 桶，同 v10）。超频抛 429 `too_many_requests`，`Retry-After` 为该窗口剩余秒数；
 * Valkey 故障抛 503 `dependency_unavailable`。
 */
final class AivideoRateLimiter
{
    /** 动作 => [每分钟, 每小时]。 */
    public const LIMITS = [
        'search'  => [30, 300],
        'preview' => [20, 200],
        'submit'  => [5, 30],
        'status'  => [120, 3600],
        'poll'    => [120, 3600],
        'remove'  => [30, 300],
        'cleanup' => [2, 10],
        'ping'    => [10, 60],
        'cron'    => [30, 300],
    ];

    private const KEY_PREFIX = 'plugin:aivideo:rl:';

    private const TTL_SLACK = 10;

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
     * 消耗一次配额。`$subject` 是计数对象：管理员 id（`a:<id>`），cron 用来源 IP（`ip:<ip>`）。
     *
     * @throws ApiException
     */
    public function consume(string $action, string $subject): void
    {
        [$perMinute, $perHour] = self::LIMITS[$action];
        $now                   = (int) floor($this->clock->now());
        $store                 = $this->cache->store('redis');
        $keys                  = [
            $store->getCacheKey(self::KEY_PREFIX . $action . ':m:' . $subject . ':' . intdiv($now, 60)),
            $store->getCacheKey(self::KEY_PREFIX . $action . ':h:' . $subject . ':' . intdiv($now, 3600)),
        ];
        $args = [(string) $perMinute, (string) $perHour, (string) (60 + self::TTL_SLACK), (string) (3600 + self::TTL_SLACK)];

        try {
            $verdict = RawRedis::run($store, static function (\Redis $handler) use ($keys, $args): int {
                $result = $handler->eval(self::CONSUME_LUA, [...$keys, ...$args], 2);
                if ($result === false) {
                    throw new RedisCommandException('AI 短视频限流计数失败');
                }

                return (int) $result;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        if ($verdict !== 0) {
            $window = $verdict === 1 ? 60 : 3600;

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $window - $now % $window)]);
        }
    }
}
