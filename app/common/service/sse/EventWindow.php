<?php

declare(strict_types=1);

namespace app\common\service\sse;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use RedisException;
use think\Cache;

/**
 * 每频道最近事件窗口（阶段 9 任务包 9A，计划正文「事件不得只存在单节点进程
 * 内存里」+「续传」）。全部状态落 Valkey，供 `Last-Event-ID` 续传补发，也是
 * 「扇出不落进程内存」的落点——A 节点发布的事件，B 节点靠读这里而不是靠共享
 * 任何 PHP 进程内变量拿到。窗口是缓存性质、可丢（`window_ttl_sec` 到期整体
 * 过期），权威数据仍在 MySQL（各业务表），续传补不到的部分由客户端回落到
 * 对应域的兜底全量拉取端点（`docs/contracts/sse.md`）。
 *
 * 每个频道用三个 Valkey key：
 * - `idx`（有序集合）：member=id、score=id，用于按 id 范围查询与滚出淘汰。
 * - `data`（哈希）：field=id、value=事件 JSON，实际载荷。
 * - `trim`（字符串）：目前为止被滚出淘汰过的最大 id；不存在＝从未滚出过。
 *   `since($channel, $lastId)` 靠「`trim` 存在且 `$lastId < trim`」判断
 *   客户端最后收到的事件与当前窗口之间是否存在已经丢失、追不回来的区间，
 *   从而决定要不要在续传响应里带上 `system.resync_required` 降级标记。
 *
 * 三个 key 的 TTL 在每次 `append()` 时一起刷新，频道连续 `window_ttl_sec`
 * 秒没有新事件即整体过期回收（含 `trim` 标记——这段时间足够长到没有客户端
 * 还举着这么旧的 `Last-Event-ID` 指望续传，见类文档顶部「窗口是缓存性质」）。
 */
final class EventWindow
{
    private const APPEND_LUA = <<<'LUA'
        local idxKey, dataKey, trimKey = KEYS[1], KEYS[2], KEYS[3]
        local id, payload, windowSize, ttl = ARGV[1], ARGV[2], tonumber(ARGV[3]), ARGV[4]

        redis.call('ZADD', idxKey, id, id)
        redis.call('HSET', dataKey, id, payload)

        local total = redis.call('ZCARD', idxKey)
        if total > windowSize then
            local overflow = total - windowSize
            local evicted = redis.call('ZRANGE', idxKey, 0, overflow - 1)
            if #evicted > 0 then
                redis.call('ZREM', idxKey, unpack(evicted))
                redis.call('HDEL', dataKey, unpack(evicted))

                local maxEvicted = tonumber(evicted[#evicted])
                local curTrim = redis.call('GET', trimKey)
                if (not curTrim) or maxEvicted > tonumber(curTrim) then
                    redis.call('SET', trimKey, maxEvicted)
                end
            end
        end

        redis.call('EXPIRE', idxKey, ttl)
        redis.call('EXPIRE', dataKey, ttl)
        redis.call('EXPIRE', trimKey, ttl)
        return 1
        LUA;

    public function __construct(private readonly Cache $cache)
    {
    }

    public function append(SseEvent $event, int $windowSize, int $windowTtlSec): void
    {
        $payload = json_encode([
            'id'      => $event->id,
            'channel' => $event->channel,
            'type'    => $event->type,
            'data'    => $event->data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $keys = $this->keys($event->channel);

        $arguments = [
            $keys['idx'],
            $keys['data'],
            $keys['trim'],
            (string) $event->id,
            $payload,
            (string) $windowSize,
            (string) $windowTtlSec,
        ];
        try {
            $store = $this->store();
            RawRedis::run($store, function (\Redis $handler) use ($arguments): void {
                if ($handler->eval(self::APPEND_LUA, $arguments, 3) === false) {
                    throw new RedisCommandException('SSE 事件窗口写入失败');
                }
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 续传：返回该频道窗口内 `id > $lastId` 的全部事件（按 id 升序），以及
     * 是否存在已经滚出窗口、追不回来的区间。
     */
    public function since(string $channel, int $lastId): SseReplayResult
    {
        try {
            $keys  = $this->keys($channel);
            $store = $this->store();

            return RawRedis::run($store, function (\Redis $handler) use ($keys, $lastId): SseReplayResult {
                return $this->readSince($handler, $keys, $lastId);
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * @param array{idx: string, data: string, trim: string} $keys
     */
    private function readSince(\Redis $handler, array $keys, int $lastId): SseReplayResult
    {
        /** @var array<int, string>|false $ids */
        $ids = $handler->zRangeByScore($keys['idx'], '(' . $lastId, '+inf');
        if ($ids === false) {
            throw new RedisCommandException('SSE 事件窗口索引读取失败');
        }

        $events = [];
        if ($ids !== []) {
            /** @var array<string, string|false>|false $rows */
            $rows = $handler->hMGet($keys['data'], $ids);
            if ($rows === false) {
                throw new RedisCommandException('SSE 事件窗口载荷读取失败');
            }
            foreach ($ids as $id) {
                $raw = $rows[$id] ?? false;
                if ($raw === false) {
                    // 命中了 idx 但 data 已经过期/被并发淘汰，跳过——客户端
                    // 只能靠 resync 标记回落全量拉取，不强行拼一个假事件。
                    continue;
                }

                /** @var array{id:int,channel:string,type:string,data:array<string,mixed>} $decoded */
                $decoded  = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $events[] = new SseEvent($decoded['id'], $decoded['channel'], $decoded['type'], $decoded['data']);
            }
        }

        usort($events, static fn (SseEvent $a, SseEvent $b): int => $a->id <=> $b->id);

        $handler->clearLastError();
        $trim = $handler->get($keys['trim']);
        if ($trim === false && $handler->getLastError() !== null) {
            throw new RedisCommandException('SSE 事件窗口淘汰标记读取失败');
        }

        $resyncRequired = $trim !== false && $lastId < (int) $trim;

        return new SseReplayResult($events, $resyncRequired);
    }

    /**
     * @return array{idx: string, data: string, trim: string}
     */
    private function keys(string $channel): array
    {
        $store = $this->store();

        return [
            'idx'  => $store->getCacheKey('sse:window:idx:' . $channel),
            'data' => $store->getCacheKey('sse:window:data:' . $channel),
            'trim' => $store->getCacheKey('sse:window:trim:' . $channel),
        ];
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
