<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use think\Cache;

/**
 * AI 短视频「整轮推进」的跨节点互斥锁。v10 用 `runtime/mpt/advance.lock` + `flock(LOCK_NB)`（`TaskRunner::advanceGuarded()`），
 * 违反无状态且多节点之间不互斥；这里改成 Valkey `SET NX EX` + 释放时 Lua 比对 token（写法同 `MeiliOperationLock`）。
 *
 * TTL 600 秒：一轮推进上限 `ADVANCE_DEADLINE`（90 秒）再加一次最慢的成片下载（`max(60, 6×60)` = 360 秒），与 v10 `LEASE_SECONDS` 同值；
 * 正常路径在 `finally` 里释放，TTL 只兜住进程被杀死来不及释放的情形。
 */
final class AivideoAdvanceLock
{
    /** 暴露为 public 仅供测试模拟「另一个节点正持有锁」，生产代码只走 acquire()/release()。 */
    public const KEY = 'plugin:aivideo:advance_lock';

    private const TTL_SECONDS = 600;

    private const RELEASE_LUA = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(private readonly Cache $cache)
    {
    }

    /**
     * 抢锁：成功返回 token，已被别的节点持有返回 null。Valkey 故障时抛异常，由调用方决定是否退化。
     */
    public function acquire(): ?string
    {
        $token = bin2hex(random_bytes(16));
        $store = $this->cache->store('redis');
        $key   = $store->getCacheKey(self::KEY);

        /** @var bool $acquired */
        $acquired = RawRedis::run($store, static function (\Redis $handler) use ($key, $token): bool {
            $handler->clearLastError();
            $result = $handler->set($key, $token, ['NX', 'EX' => self::TTL_SECONDS]);
            if ($result === false && $handler->getLastError() !== null) {
                throw new RedisCommandException('AI 短视频推进锁申请失败');
            }

            return $result;
        });

        return $acquired ? $token : null;
    }

    public function release(string $token): void
    {
        $store = $this->cache->store('redis');
        $key   = $store->getCacheKey(self::KEY);
        RawRedis::run($store, static function (\Redis $handler) use ($key, $token): void {
            if ($handler->eval(self::RELEASE_LUA, [$key, $token], 1) === false) {
                throw new RedisCommandException('AI 短视频推进锁释放失败');
            }
        });
    }
}
