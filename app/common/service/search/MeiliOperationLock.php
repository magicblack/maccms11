<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use think\Cache;

/**
 * 阶段 5D-3「后台管理与自检」计划独立审核第一轮返工（P1）：`POST
 * /admin/meili/reindex`、`POST /admin/meili/clear`、`php think meili:reindex`
 * 三个入口都会对同一个活跃索引做「清空 + 重新灌入」/「清空」，并发触发
 * 会互相踩踏（后一个的 `deleteAllDocuments()` 清掉前一个还没写完的文档，
 * 或两边同时往同一批文档上写不同批次），因此三者共用同一把跨进程互斥锁。
 *
 * 用 Valkey `SET key value NX EX ttl` 抢锁（同 `MeiliBreaker` 既有写法：
 * 状态是运行时信号，不进节点本地磁盘，key 不经 `CacheKey` 那套「按域整体
 * 失效」的领域缓存语义，直接用固定字符串 key）；释放锁前先用 Lua 脚本
 * 原子比对锁里存的值是不是自己持有的那个 token 再删——避免这种时序问题：
 * A 持锁期间恰好因为 TTL 到期自然释放，B 抢到新锁开始跑，此时 A 才收尾
 * 调用 `release()`，如果不比对 token 直接 `DEL`，会把 B 的锁误删掉。
 */
final class MeiliOperationLock
{
    /**
     * 暴露为 `public` 仅供测试在断言失败提前退出时兜底强制解锁用
     * （直接对这个 key 做 Redis `DEL`，不走 `release()` 的 token 比对——
     * 测试清理不需要那层保护），生产代码不应该直接使用这个常量。
     */
    public const KEY = 'meili:admin:reindex_lock';

    /**
     * 兜底 TTL：正常路径下 `acquire()` 成功后无论重建/清空跑多久，结束时
     * 调用方都会在 `finally` 里主动 `release()`，这个 TTL 只在进程被信号
     * 杀死、PHP 致命错误等来不及执行 `finally` 的场景兜底——按 5D-1 交付
     * 说明的验收口径，全量重建通常是分钟级；10 分钟远超本仓库当前内容
     * 规模下的正常耗时，同时保证真的卡死时锁不会永久残留、需要人工介入
     * 才能清除。
     */
    private const TTL_SECONDS = 600;

    /**
     * `KEYS[1]`=锁 key，`ARGV[1]`=调用方持有的 token；锁当前值等于这个
     * token 才删除，否则不动（返回 0）——防止误删别人持有的锁，见类顶部
     * docblock。
     */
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
     * 是否已有其它请求/进程持有这把锁；供 `GET /admin/meili/status` 的
     * `reindexing` 字段展示，不做加锁语义（只读判断，读完到调用方真正
     * 想操作之间存在竞态，这是预期的——真正的互斥靠 `acquire()`）。
     */
    public function isLocked(): bool
    {
        return $this->store()->has(self::KEY);
    }

    /**
     * 尝试获取锁。成功返回一个随机 token（`release()` 时必须传回同一个
     * 值），失败（锁已被其它请求/进程持有）返回 `null`。
     */
    public function acquire(): ?string
    {
        $token = bin2hex(random_bytes(16));
        $key   = $this->store()->getCacheKey(self::KEY);

        $store = $this->store();
        /** @var bool $acquired phpredis `set()` 传选项数组时按 `bool` 返回是否成功 */
        $acquired = RawRedis::run($store, function (\Redis $handler) use ($key, $token): bool {
            $handler->clearLastError();
            $result = $handler->set($key, $token, ['NX', 'EX' => self::TTL_SECONDS]);
            if ($result === false && $handler->getLastError() !== null) {
                throw new RedisCommandException('Meili 操作锁申请失败');
            }

            return $result;
        });

        return $acquired ? $token : null;
    }

    /**
     * 释放锁；`$token` 必须是 `acquire()` 成功时返回的那个值，值不匹配
     * （锁已经因 TTL 过期被别人抢走）时不动，见类顶部 docblock。
     */
    public function release(string $token): void
    {
        $key = $this->store()->getCacheKey(self::KEY);

        $store = $this->store();
        RawRedis::run($store, function (\Redis $handler) use ($key, $token): void {
            if ($handler->eval(self::RELEASE_LUA, [$key, $token], 1) === false) {
                throw new RedisCommandException('Meili 操作锁释放失败');
            }
        });
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
