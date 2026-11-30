<?php

declare(strict_types=1);

namespace app\common\service\playfail;

use app\common\cache\RawRedis;
use Redis;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 播放失败「最近失败 IP」的 Valkey 侧存储。
 *
 * v10 每次上报都把 `last_fail_ip` 写成本次的客户端 IP（`model/VodPlayFail.php:76-135`）。v11 的计数走异步缓冲，
 * 缓冲只承载整数增量，IP 这种「最后写入者胜」的字符串放不进去，所以上报时按缓冲 member（`<vod_id>:<sid>:<nid>`）
 * 另存一份，`VodPlayFailFlusher` 刷写时一次 `MGET` 取回写进 `last_fail_ip`。每个 key 自带 TTL，不长期累积；
 * 状态只在 Valkey，不碰本地磁盘。
 *
 * 读写失败都只记 warning、不抛：与 `CounterBuffer::incr()` 的降级口径一致，丢一个 IP 不能让上报或整批刷写失败。
 */
final class PlayFailIpStore
{
    private const TTL = 604800;

    public static function key(string $member): string
    {
        return "buffer:attr:vod_play_fail:last_fail_ip:{$member}";
    }

    public function remember(string $member, string $ip): void
    {
        try {
            $store = Cache::store('redis');
            RawRedis::run($store, static function (Redis $redis) use ($store, $member, $ip): void {
                $redis->set($store->getCacheKey(self::key($member)), $ip, ['ex' => self::TTL]);
            });
        } catch (Throwable $e) {
            Log::record(sprintf('播放失败 IP 写入失败 member=%s: %s', $member, $e->getMessage()), 'warning');
        }
    }

    /**
     * @param array<int, string> $members
     *
     * @return array<string, string> member => IP，取不到的 member 不出现
     */
    public function fetch(array $members): array
    {
        if ($members === []) {
            return [];
        }

        try {
            $store  = Cache::store('redis');
            $values = RawRedis::run($store, static function (Redis $redis) use ($store, $members): mixed {
                return $redis->mGet(array_map(static fn (string $member): string => $store->getCacheKey(self::key($member)), $members));
            });
        } catch (Throwable $e) {
            Log::record(sprintf('播放失败 IP 读取失败: %s', $e->getMessage()), 'warning');

            return [];
        }

        if (!is_array($values)) {
            Log::record('播放失败 IP 读取失败: MGET 返回 false', 'warning');

            return [];
        }

        /** @var array<int, mixed> $values */
        $values = array_values($values);
        $result = [];
        foreach (array_values($members) as $i => $member) {
            $value = $values[$i] ?? false;
            if (is_string($value) && $value !== '') {
                $result[$member] = $value;
            }
        }

        return $result;
    }
}
