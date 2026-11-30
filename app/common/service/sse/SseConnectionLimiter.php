<?php

declare(strict_types=1);

namespace app\common\service\sse;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\NodeIdentity;
use RedisException;
use think\Cache;

/**
 * 单节点 SSE 并发连接数上限（阶段 9 任务包 9A，计划正文「必须实配连接
 * 上限」+ 硬性要求 2）。计数必须跨进程可见（classic 模式一条连接就是一个
 * 独立 PHP 进程/请求，不能用进程内静态变量计数），且连接异常中断（进程被
 * kill、FrankenPHP worker 崩溃）时必须能自动回收，不依赖"连接结束时执行
 * 到 `release()`"这个前提——那一步在进程被强杀时根本不会执行。
 *
 * 实现：Valkey 有序集合，member=连接 id，score=这条连接的租约到期时间戳
 * （不是拿 Redis 的 key TTL，而是自己算的到期时间，写进 score——这样"当前
 * 有效连接数"就是 `ZCOUNT(now, +inf)`，不需要真的等 key 过期，`acquire()`
 * 每次都会先把 score 已经过期的成员清掉再计数，天然自愈）。`SseHub` 在心跳
 * 循环里定期 `renew()` 续租；正常结束时 `release()` 直接摘除；异常中断时
 * 谁都不会再来 `renew()`，租约到期后下一次任何请求调用 `acquire()`/
 * `renew()` 触发的清理都会把这条过期成员冲掉——不需要额外的清理任务，
 * 也不是裸 `INCR`/`DECR`（那种计数在进程被杀时永远不会执行到 `DECR`，
 * 计数只增不减，最终把所有连接槽位永久占满）。
 *
 * 独立审核 P1-2 返工：计数 key 按节点隔离（`NodeIdentity`），不是全站
 * 单一 key。规范与 `docs/contracts/sse.md` 第 5 节写的都是**单节点**并发
 * 连接上限——这条限制保护的是单个节点自己的进程池不被打满，全局计数器
 * 挡不住负载均衡把连接全压到一个节点上（那种情况下全局计数器只会在其它
 * 节点毫无压力时提前拒绝新连接，起不到保护作用）。改成按节点隔离后，
 * 两个不同节点各自独立计数、互不挤占（见
 * `tests/Unit/SseConnectionLimiterNodeIsolationTest.php`）。
 */
final class SseConnectionLimiter
{
    private const KEY = 'sse:conns';

    private const ACQUIRE_LUA = <<<'LUA'
        local key, member, now, expireAt, maxConnections = KEYS[1], ARGV[1], tonumber(ARGV[2]), ARGV[3], tonumber(ARGV[4])

        redis.call('ZREMRANGEBYSCORE', key, '-inf', now)

        local current = redis.call('ZCARD', key)
        if current >= maxConnections then
            return 0
        end

        redis.call('ZADD', key, expireAt, member)
        return 1
        LUA;

    public function __construct(private readonly Cache $cache, private readonly NodeIdentity $nodeIdentity)
    {
    }

    /**
     * 尝试占用一个连接槽位。`$leaseTtlSec` 是这条连接在没有任何续租调用的
     * 情况下最多还能"赖"多久——`SseHub` 用 `heartbeat_sec` 的倍数，保证只要
     * 心跳还在正常发送，租约就不会在连接仍然存活时意外到期。
     */
    public function acquire(string $connectionId, int $leaseTtlSec, float $now, int $maxConnections): bool
    {
        try {
            $key = $this->key();

            return RawRedis::run($this->store(), function (\Redis $handler) use ($key, $connectionId, $leaseTtlSec, $now, $maxConnections): bool {
                $result = $handler->eval(self::ACQUIRE_LUA, [
                    $key,
                    $connectionId,
                    (string) $now,
                    (string) ($now + $leaseTtlSec),
                    (string) $maxConnections,
                ], 1);
                if ($result === false) {
                    throw new RedisCommandException('SSE 连接槽位申请失败');
                }

                return (int) $result === 1;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    public function renew(string $connectionId, int $leaseTtlSec, float $now): void
    {
        try {
            $key = $this->key();
            RawRedis::run($this->store(), function (\Redis $handler) use ($key, $connectionId, $leaseTtlSec, $now): void {
                /** @var int|false|\Redis $result */
                $result = $handler->zAdd($key, ['CH'], $now + $leaseTtlSec, $connectionId);
                if ($result === false) {
                    throw new RedisCommandException('SSE 连接租约续期失败');
                }
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    public function release(string $connectionId): void
    {
        try {
            $key = $this->key();
            RawRedis::run($this->store(), function (\Redis $handler) use ($key, $connectionId): void {
                if ($handler->zRem($key, $connectionId) === false) {
                    throw new RedisCommandException('SSE 连接槽位释放失败');
                }
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 当前节点的存活连接数（阶段 17「监控与安全」计划任务包 17B，取舍 3：
     * SSE 当前连接数指标复用本类既有计数，不新建第二套计数链路）。先清掉
     * 已过期的成员再 `ZCARD`，与 `acquire()` 里 `ACQUIRE_LUA` 的自愈逻辑
     * 一致——不这样做的话，租约过期但还没有新连接触发清理的成员会被
     * 误计入"当前存活"。
     */
    public function count(float $now): int
    {
        try {
            $key   = $this->key();
            $store = $this->store();

            return RawRedis::run($store, function (\Redis $handler) use ($key, $now): int {
                if ($handler->zRemRangeByScore($key, '-inf', (string) $now) === false) {
                    throw new RedisCommandException('SSE 过期连接清理失败');
                }

                $count = $handler->zCard($key);
                if ($count === false) {
                    throw new RedisCommandException('SSE 连接计数失败');
                }

                return (int) $count;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    private function key(): string
    {
        return $this->store()->getCacheKey(self::KEY . ':' . $this->nodeIdentity->id());
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
