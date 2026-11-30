<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\cache\RawRedis;
use Redis;
use think\Cache;
use think\cache\Driver;
use think\facade\Log;
use Throwable;

/**
 * 读取类端点异常访问的“降速”标记（阶段 17「监控与安全」计划任务包
 * 17D，取舍 5：「读取类端点在超阈值时只降速不封」）。
 *
 * 与 `IpBlockService` 的封禁状态是两回事：本类只在 Valkey 里放一个带
 * TTL 的短期标记，**不落库**——降速是软性的、瞬时的信号，不是需要事后
 * 追责的封禁事件，本身也不需要"库里可查询的事件记录"（取舍 6 只要求
 * 封禁状态如此）；触发降速这件事本身仍然会记进 `access_anomaly`
 * （`disposition='throttle'`），可查询的是"发生过降速"这个事实，不是
 * 降速标记本身的存续状态。
 *
 * **Valkey 故障时 fail-open**（`mark()`/`isThrottled()` 均吞掉异常）：
 * 降速本来就是锦上添花的保护，不是安全关键控制（真正的安全关键控制是
 * `IpBlockService` 的封禁，那里的 fail-open 已经有完整论证），没有理由
 * 为一个软性保护再引入更复杂的降级路径。
 */
final class ThrottleService
{
    private const KEY_PREFIX = 'security:throttle:';

    public function __construct(private readonly Cache $cache)
    {
    }

    public function mark(string $ipBucket, int $seconds): void
    {
        try {
            $this->store()->set(self::key($ipBucket), '1', max(1, $seconds));
        } catch (Throwable $e) {
            Log::warning('ThrottleService::mark() 写入 Valkey 失败，本次降速标记未生效：' . $e->getMessage());
        }
    }

    /**
     * ：同时查多个键（本 IP 键 + 所在段键），一次 MGET、一次 Valkey 往返，与原先只查段键的 `isThrottled()` 相同。
     * 空串键忽略；任一键存在即降速。Valkey 故障同样 fail-open。
     *
     * @param list<string> $ipBuckets
     */
    public function isThrottledAny(array $ipBuckets): bool
    {
        $ipBuckets = array_values(array_filter($ipBuckets, static fn (string $b): bool => $b !== ''));
        if ($ipBuckets === []) {
            return false;
        }

        try {
            $store = $this->store();
            $keys  = array_map(static fn (string $b): string => $store->getCacheKey(self::key($b)), $ipBuckets);
            /** @var array<int, mixed>|false $values */
            $values = RawRedis::run($store, static fn (Redis $redis): array|false => $redis->mGet($keys));
            if (!is_array($values)) {
                return false;
            }
            foreach ($values as $value) {
                if ($value !== false && $value !== null) {
                    return true;
                }
            }

            return false;
        } catch (Throwable $e) {
            Log::warning('ThrottleService::isThrottledAny() 读取 Valkey 失败，本次判定放行：' . $e->getMessage());

            return false;
        }
    }

    /**
     * ：降速标记落到单个访客时用的键。IPv4 就是地址本身；IPv6 取 /64（同一用户的隐私地址都在一个 /64 里，
     * 按 /128 打标记会被轮换地址绕过）。无法解析返回空串。
     */
    public static function ipKey(string $ip): string
    {
        $bin = @inet_pton(trim($ip));
        if ($bin === false) {
            return '';
        }
        if (strlen($bin) === 4) {
            return (string) inet_ntop($bin);
        }
        if (strlen($bin) !== 16) {
            return '';
        }

        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    public function isThrottled(string $ipBucket): bool
    {
        try {
            return $this->store()->get(self::key($ipBucket)) !== null;
        } catch (Throwable $e) {
            Log::warning('ThrottleService::isThrottled() 读取 Valkey 失败，本次判定放行：' . $e->getMessage());

            return false;
        }
    }

    private static function key(string $ipBucket): string
    {
        return self::KEY_PREFIX . $ipBucket;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
