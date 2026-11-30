<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use Redis;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 异常访问的按 IP 分钟桶（，v10 `application/common/util/MonitorBucket.php:60-92,399-549` 的 `addIp()`/`drainClosedIp()`）。
 *
 * v10 存在本地 flock 分片 JSON 文件；v11 无状态，改存 Valkey：
 * - `monitor:abn:m:{statMin}`：hash，字段 `{ip}|{h|e4|e5|scan|bad_ua|blk}` 为计数，`{ip}|ua`、`{ip}|path` 为最近一次的 UA 与路径；
 * - `monitor:abn:s:{statMin}:{shard}`：该分片已追踪的 IP 集合（基数上限，见下）；
 * - `monitor:abn:minutes`：有数据的分钟集合，供取出时枚举。
 *
 * **IP 基数上限**（v10 本类最重要的一道防护：随机源 IP 洪水不能把桶撑爆、让监控变成放大器）：按 `crc32(ip) % 64` 分片，
 * 每片最多追踪 `security.anomaly_track_max_ip` 个 IP（50..2000，v10 每个分片文件同一上限）；满了以后新 IP 并入 `__overflow`，
 * 只累加计数、不记 UA 与路径（v10 同）。一次 `record()` 是一条 Lua（一次 Valkey 往返），键 2 小时过期。
 *
 * **绝不抛异常**（同 `MetricsService` 写入方法）：写入失败只记日志，请求照常返回。
 */
final class AbnormalAccessBucket
{
    public const OVERFLOW_IP = '__overflow';

    /** 计数字段（v10 同名） */
    public const COUNT_FIELDS = ['h', 'e4', 'e5', 'scan', 'bad_ua', 'blk'];

    private const KEY_PREFIX = 'monitor:abn:';
    private const SHARDS     = 64;
    private const TTL        = 7200;

    /** v10 `MonitorBucket::addIpFile()` 对 UA、路径截到 255 字符。 */
    private const META_MAX_LENGTH = 255;

    public function __construct(private readonly Cache $cache)
    {
    }

    /**
     * @param array<string, int> $delta 计数增量，键为 {@see COUNT_FIELDS}
     */
    public function record(int $timestamp, string $ip, array $delta, string $ua, string $path, int $maxIp): void
    {
        $ip = trim($ip);
        if ($ip === '' || $ip === '0.0.0.0' || $delta === []) {
            return;
        }
        $statMin = intdiv($timestamp, 60) * 60;
        $args    = [$ip, (string) min(2000, max(50, $maxIp)), (string) self::TTL, (string) $statMin, mb_substr($ua, 0, self::META_MAX_LENGTH), mb_substr($path, 0, self::META_MAX_LENGTH)];
        foreach ($delta as $field => $n) {
            if ($n > 0 && in_array($field, self::COUNT_FIELDS, true)) {
                $args[] = $field;
                $args[] = (string) $n;
            }
        }

        try {
            $store = $this->store();
            $keys  = [
                $store->getCacheKey(self::KEY_PREFIX . 'm:' . $statMin),
                $store->getCacheKey(self::KEY_PREFIX . 's:' . $statMin . ':' . (crc32($ip) % self::SHARDS)),
                $store->getCacheKey(self::KEY_PREFIX . 'minutes'),
            ];
            RawRedis::run($store, static function (Redis $redis) use ($keys, $args): void {
                $script = <<<'LUA'
                    local ip = ARGV[1]
                    if redis.call('SISMEMBER', KEYS[2], ip) == 0 then
                        if redis.call('SCARD', KEYS[2]) >= tonumber(ARGV[2]) then
                            ip = '__overflow'
                        else
                            redis.call('SADD', KEYS[2], ip)
                            redis.call('EXPIRE', KEYS[2], ARGV[3])
                        end
                    end
                    for i = 7, #ARGV, 2 do
                        redis.call('HINCRBY', KEYS[1], ip .. '|' .. ARGV[i], ARGV[i + 1])
                    end
                    if ip ~= '__overflow' then
                        redis.call('HSET', KEYS[1], ip .. '|ua', ARGV[5], ip .. '|path', ARGV[6])
                    end
                    redis.call('EXPIRE', KEYS[1], ARGV[3])
                    redis.call('SADD', KEYS[3], ARGV[4])
                    redis.call('EXPIRE', KEYS[3], ARGV[3])
                    return 1
                    LUA;
                if ($redis->eval($script, [...$keys, ...$args], 3) !== 1) {
                    throw new RedisCommandException('异常访问分钟桶写入失败：' . (string) $redis->getLastError());
                }
            });
        } catch (Throwable $e) {
            Log::error('AbnormalAccessBucket::record 写入失败，本次计数已丢弃：' . $e->getMessage());
        }
    }

    /**
     * 取出并删除已结束的分钟（`statMin < floor(now/60)*60`，当前分钟还在被写入，不碰）。只回补最近 `$maxMinutes` 分钟，
     * 更早的直接丢弃（v10 `drainIpFile()`：cron 停机后恢复不会一次拉一整天）。每分钟 `HGETALL`+`DEL` 在一个 MULTI 里，
     * 并发的两次取出不会重复计数。Valkey 不可用时抛出（调用方本轮跳过，不当成「没有数据」）；某一分钟的键类型被污染时只丢那一分钟
     * 并记日志。
     *
     * @return array<int, array<string, array<string, int|string>>> [statMin => [ip => ['h' => N, …, 'ua' => …, 'path' => …]]]，按分钟升序
     */
    public function drainClosed(int $now, int $maxMinutes = 30): array
    {
        $closed  = intdiv($now, 60) * 60;
        $backlog = max(1, min(120, $maxMinutes));
        $oldest  = $closed - $backlog * 60;
        $store   = $this->store();
        $setKey  = $store->getCacheKey(self::KEY_PREFIX . 'minutes');

        /** @var array<int, array<string, string>> $raw */
        $raw = RawRedis::run($store, static function (Redis $redis) use ($store, $setKey, $closed, $oldest): array {
            $members = $redis->sMembers($setKey);
            if (!is_array($members)) {
                throw new RedisCommandException('读取异常访问分钟集合失败');
            }
            $minutes = array_values(array_filter(array_map('intval', $members), static fn (int $m): bool => $m < $closed));
            sort($minutes);

            $out = [];
            foreach ($minutes as $minute) {
                $key = $store->getCacheKey(self::KEY_PREFIX . 'm:' . $minute);
                // 该分钟的 64 个分片 IP 集合一并删掉（分钟已结束，不会再写入），不留着等 TTL。
                $shardKeys = array_map(static fn (int $s): string => $store->getCacheKey(self::KEY_PREFIX . 's:' . $minute . ':' . $s), range(0, self::SHARDS - 1));
                if ($minute < $oldest) {
                    $redis->del([$key, ...$shardKeys]);
                    $redis->sRem($setKey, (string) $minute);

                    continue;
                }
                $result = $redis->multi()->hGetAll($key)->del([$key, ...$shardKeys])->sRem($setKey, (string) $minute)->exec();
                if (!is_array($result)) {
                    throw new RedisCommandException('取出异常访问分钟桶失败：' . (string) $redis->getLastError());
                }
                if (!is_array($result[0])) {
                    // 这一分钟的键类型被污染（WRONGTYPE）：MULTI 不回滚，DEL/SREM 已执行，键已清掉。只丢这一分钟并记日志，
                    // 不抛——抛出会连带丢掉本轮已取出（已从 Valkey 删除）的其它分钟。
                    Log::error("AbnormalAccessBucket::drainClosed 分钟 {$minute} 的计数无法读取，已丢弃：" . (string) $redis->getLastError());

                    continue;
                }
                $out[$minute] = $result[0];
            }

            return $out;
        });

        $buckets = [];
        foreach ($raw as $minute => $fields) {
            foreach ($fields as $field => $value) {
                $pos = strrpos((string) $field, '|');
                if ($pos === false) {
                    continue;
                }
                $ip   = substr((string) $field, 0, $pos);
                $kind = substr((string) $field, $pos + 1);
                if ($kind === 'ua' || $kind === 'path') {
                    $buckets[$minute][$ip][$kind] = (string) $value;
                } elseif (in_array($kind, self::COUNT_FIELDS, true)) {
                    $buckets[$minute][$ip][$kind] = (int) $value;
                }
            }
        }

        return $buckets;
    }

    /**
     * ：只读、不删除——当前分钟与上一分钟里每个 IP 的单分钟最大计数（`h`/`e4`），供 `AnomalyDetector`
     * 把段级命中的降速落到达标的单个 IP 上。`AnomalyDetector` 每轮先于 `AbnormalAccessDetector::run()`（取出并删除）执行，
     * 上一分钟此时还在。`__overflow` 不是 IP，跳过。Valkey 不可用时抛出（调用方回退按段降速）。
     *
     * @return array<string, array{h: int, e4: int}>
     */
    public function peekRecentMax(int $now): array
    {
        $current = intdiv($now, 60) * 60;
        $store   = $this->store();
        $keys    = [$store->getCacheKey(self::KEY_PREFIX . 'm:' . ($current - 60)), $store->getCacheKey(self::KEY_PREFIX . 'm:' . $current)];

        /** @var list<mixed> $hashes */
        $hashes = RawRedis::run($store, static fn (Redis $redis): array => array_map(static fn (string $key): mixed => $redis->hGetAll($key), $keys));

        $out = [];
        foreach ($hashes as $fields) {
            if (!is_array($fields)) {
                throw new RedisCommandException('读取异常访问分钟桶失败');
            }
            foreach ($fields as $field => $value) {
                $pos = strrpos((string) $field, '|');
                if ($pos === false) {
                    continue;
                }
                $ip   = substr((string) $field, 0, $pos);
                $kind = substr((string) $field, $pos + 1);
                if ($ip === self::OVERFLOW_IP || ($kind !== 'h' && $kind !== 'e4')) {
                    continue;
                }
                $out[$ip] ??= ['h' => 0, 'e4' => 0];
                $out[$ip][$kind] = max($out[$ip][$kind], (int) $value);
            }
        }

        return $out;
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
