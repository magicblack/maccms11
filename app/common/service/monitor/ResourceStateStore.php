<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\cache\driver\TimeoutAwareRedis;
use app\common\cache\RawRedis;
use app\common\util\Clock;
use Redis;
use think\Cache;
use Throwable;

/**
 * 资源采样的 Valkey 状态：节点快照、节点集合、做差基准、MySQL/Valkey 采样选主锁。
 * 全部走 `RawRedis::run()`（纳入请求内短路与读超时），状态只在 Valkey，不写节点本地磁盘（无状态铁律）。
 *
 * - `resource:snap:<nodeKey>`：节点快照 JSON，TTL {@see self::SNAPSHOT_TTL}；`resource:snap:service`：MySQL/Valkey 服务类快照。
 *   **TTL 取 900 秒（= 剔除线）而不是 issue 写的 180 秒**：issue 同时要求「超过 5 分钟没更新标 `stale`、超过 15 分钟才剔除」，
 *   快照 key 若 180 秒就过期，`stale` 区间永远走不到（节点在 3 分钟时已整个消失）；两者自洽只有一种取法。
 * - `resource:nodes`：有序集合，分值 = 采样时间戳；读时顺带删除超过 15 分钟的成员。
 * - `resource:prev:<nodeKey>` / `resource:prev:service`：做差基准（上一次原始累计值与时刻），TTL 300 秒。
 * - `resource:leader:service`：`SET NX EX 90`，值为持有者 `nodeKey`；持有者每轮用 Lua「值等于自己才 `EXPIRE`」续期。
 * - `resource:capabilities`：哈希，字段 = 来源（`nodeKey` 或 `service`），值 = `{at, skipped}` JSON，
 *   即 v10 `MonitorState` 的 `capabilities`（取不到的指标与原因）；整个 key TTL {@see self::CAPABILITIES_TTL}。
 *
 * `nodeKey` 只允许 `[A-Za-z0-9._#/-]`，其余替换为 `_`，长度上限 128（{@see self::nodeKey()}）。
 */
final class ResourceStateStore
{
    public const SNAPSHOT_TTL        = 900;
    public const PREV_TTL            = 300;
    public const LEADER_TTL          = 90;
    public const STALE_AFTER_SECONDS = 300;
    public const DROP_AFTER_SECONDS  = 900;
    public const CAPABILITIES_TTL    = 86400;

    private const NODES_KEY   = 'nodes';
    private const SERVICE_KEY = 'service';

    public function __construct(private readonly Cache $cache, private readonly Clock $clock)
    {
    }

    /** 存储键：`<主机名[#容器短 ID]>/<角色>`，非法字符替换为 `_`，最长 128。 */
    public static function nodeKey(string $node, string $role): string
    {
        $key = substr((string) preg_replace('~[^A-Za-z0-9._#/-]~', '_', $node . '/' . $role), 0, 128);

        return $key === '' ? 'unknown/web' : $key;
    }

    /** 本请求内已确认 Valkey 不可用（读端据此不再触碰，避免 N × 读超时叠加）。 */
    public function isUnavailableThisRequest(): bool
    {
        $store = $this->cache->store('redis');

        return $store instanceof TimeoutAwareRedis && $store->isUnavailableThisRequest();
    }

    /**
     * @param array<string, mixed> $snapshot 节点项（含 `collected_at`）
     *
     * @throws ResourceStateUnavailableException
     */
    public function writeSnapshot(string $nodeKey, array $snapshot): void
    {
        $this->guard('写资源快照', function (Redis $redis) use ($nodeKey, $snapshot): void {
            $now = $this->clock->now();
            $this->check($redis->set($this->key('snap:' . $nodeKey), self::encode($snapshot), ['EX' => self::SNAPSHOT_TTL]));
            $this->check($redis->zAdd($this->key(self::NODES_KEY), $now, $nodeKey));
        });
    }

    /**
     * @param array<string, mixed> $services `['mysql' => ?array, 'valkey' => ?array, 'collected_at' => string]`
     *
     * @throws ResourceStateUnavailableException
     */
    public function writeServiceSnapshot(array $services): void
    {
        $this->guard('写服务资源快照', function (Redis $redis) use ($services): void {
            $this->check($redis->set($this->key('snap:' . self::SERVICE_KEY), self::encode($services), ['EX' => self::SNAPSHOT_TTL]));
        });
    }

    /**
     * @return array<string, mixed>|null 基准不存在（首次/已过期）为 `null`
     *
     * @throws ResourceStateUnavailableException
     */
    public function readPrev(string $stateKey): ?array
    {
        /** @var string|false $raw */
        $raw = $this->guard('读做差基准', fn (Redis $redis): mixed => $redis->get($this->key('prev:' . $stateKey)));

        return is_string($raw) ? self::decode($raw) : null;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @throws ResourceStateUnavailableException
     */
    public function writePrev(string $stateKey, array $state): void
    {
        $this->guard('写做差基准', function (Redis $redis) use ($stateKey, $state): void {
            $this->check($redis->set($this->key('prev:' . $stateKey), self::encode($state), ['EX' => self::PREV_TTL]));
        });
    }

    /**
     * 记一个来源本轮取不到的指标与原因。`$skipped` 为空也写——表示「这一来源这一轮什么都取到了」，
     * 覆盖掉它上一轮的原因。
     *
     * @param array<string, string> $skipped
     *
     * @throws ResourceStateUnavailableException
     */
    public function writeCapabilities(string $source, array $skipped): void
    {
        $this->guard('写采集能力', function (Redis $redis) use ($source, $skipped): void {
            $key     = $this->key('capabilities');
            $replies = $redis->multi(Redis::PIPELINE)
                ->hSet($key, $source, self::encode(['at' => (int) $this->clock->now(), 'skipped' => $skipped]))
                ->expire($key, self::CAPABILITIES_TTL)
                ->exec();
            if (!is_array($replies) || in_array(false, $replies, true)) {
                throw new ResourceStateUnavailableException('写采集能力失败（key 类型异常或连接异常）');
            }
        });
    }

    /**
     * 合并各来源的「取不到的指标与原因」（同名键以较新的来源为准）。
     *
     * @return array{collected_at: ?string, skipped: array<string, string>}
     *
     * @throws ResourceStateUnavailableException
     */
    public function readCapabilities(): array
    {
        /** @var array<string, string>|false $raw */
        $raw = $this->guard('读采集能力', fn (Redis $redis): mixed => $redis->hGetAll($this->key('capabilities')));
        if (!is_array($raw)) {
            throw new ResourceStateUnavailableException('读取采集能力失败（key 类型异常）');
        }
        $entries = [];
        foreach ($raw as $value) {
            $data = self::decode((string) $value);
            if ($data !== null && is_int($data['at'] ?? null) && is_array($data['skipped'] ?? null)) {
                $entries[] = $data;
            }
        }
        usort($entries, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $skipped = [];
        $latest  = null;
        foreach ($entries as $entry) {
            foreach ($entry['skipped'] as $k => $reason) {
                if (is_string($reason)) {
                    $skipped[(string) $k] = $reason;
                }
            }
            $latest = $entry['at'];
        }
        ksort($skipped, SORT_STRING);

        return ['collected_at' => $latest === null ? null : date('Y-m-d H:i:s', $latest), 'skipped' => $skipped];
    }

    /**
     * MySQL/Valkey 采样选主：持有者先用 Lua 续期（值等于自己才 `EXPIRE`），否则 `SET NX EX 90` 抢锁。
     * 返回是否是本轮的采样者；抢不到就跳过 service 类指标。
     *
     * @throws ResourceStateUnavailableException
     */
    public function acquireServiceLeader(string $holder): bool
    {
        /** @var bool $leader */
        $leader = $this->guard('抢资源采样主锁', function (Redis $redis) use ($holder): bool {
            $key     = $this->key('leader:service');
            $renewed = $redis->eval(
                "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('EXPIRE', KEYS[1], ARGV[2]) else return 0 end",
                [$key, $holder, (string) self::LEADER_TTL],
                1,
            );
            if ($renewed === 1) {
                return true;
            }
            if ($renewed === false) {
                throw new ResourceStateUnavailableException('主锁续期失败');
            }
            // phpredis 的 getLastError() 不会自动清零：先清，才能把「NX 没抢到（返回 false 且无错误）」与真错误区分开。
            $redis->clearLastError();
            $set = $redis->set($key, $holder, ['NX', 'EX' => self::LEADER_TTL]);
            if ($set === false && $redis->getLastError() !== null) {
                throw new ResourceStateUnavailableException('抢主锁失败：' . $redis->getLastError());
            }

            return $set !== false;
        });

        return $leader;
    }

    /**
     * 读全部节点与服务类快照：一次 pipeline（删除超过 15 分钟的成员 + 取全部成员与分值）、一次 `MGET`，
     * 最多两次往返。节点按 `nodeKey` 升序；超过 5 分钟没更新的 `stale=true`；快照 key 已过期（只剩集合成员）的节点不返回。
     * 集合 key 被写成别的类型、命令返回 `false` 时抛 {@see ResourceStateUnavailableException}，不当成「没有节点」。
     *
     * @return array{nodes: array<int, array<string, mixed>>, services: array<string, mixed>|null}
     *
     * @throws ResourceStateUnavailableException
     */
    public function readAll(): array
    {
        /** @var array{nodes: array<int, array<string, mixed>>, services: array<string, mixed>|null} $result */
        $result = $this->guard('读资源快照', function (Redis $redis): array {
            $now     = $this->clock->now();
            $nodes   = $this->key(self::NODES_KEY);
            $replies = $redis->multi(Redis::PIPELINE)
                ->zRemRangeByScore($nodes, '-inf', '(' . (string) ($now - self::DROP_AFTER_SECONDS))
                ->zRange($nodes, 0, -1, true)
                ->exec();
            $members = is_array($replies) ? ($replies[1] ?? false) : false;
            if (!is_array($members)) {
                throw new ResourceStateUnavailableException('读取节点集合失败（key 类型异常或连接异常）');
            }

            $keys = array_map('strval', array_keys($members));
            sort($keys, SORT_STRING);
            $mget = $redis->mget(array_merge(
                array_map(fn (string $k): string => $this->key('snap:' . $k), $keys),
                [$this->key('snap:' . self::SERVICE_KEY)],
            ));
            if (!is_array($mget) || count($mget) !== count($keys) + 1) {
                throw new ResourceStateUnavailableException('读取节点快照失败');
            }
            /** @var list<string|false> $mget */
            $mget = array_values($mget);

            $out = [];
            foreach ($keys as $index => $nodeKey) {
                $snapshot = is_string($mget[$index]) ? self::decode($mget[$index]) : null;
                if ($snapshot === null) {
                    continue;
                }
                $snapshot['stale'] = ($now - (float) $members[$nodeKey]) > self::STALE_AFTER_SECONDS;
                $out[]             = $snapshot;
            }
            $serviceRaw = $mget[count($keys)];

            return ['nodes' => $out, 'services' => is_string($serviceRaw) ? self::decode($serviceRaw) : null];
        });

        return $result;
    }

    /**
     * @template T
     *
     * @param callable(Redis): T $callback
     *
     * @return T
     *
     * @throws ResourceStateUnavailableException
     */
    private function guard(string $what, callable $callback): mixed
    {
        try {
            return RawRedis::run($this->cache->store('redis'), $callback);
        } catch (ResourceStateUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ResourceStateUnavailableException($what . '失败：' . $e->getMessage(), $e);
        }
    }

    private function check(mixed $result): void
    {
        if ($result === false) {
            throw new ResourceStateUnavailableException('Valkey 命令返回 false');
        }
    }

    private function key(string $name): string
    {
        return $this->cache->store('redis')->getCacheKey('resource:' . $name);
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $raw): ?array
    {
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }
}
