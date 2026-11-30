<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\service\ConfigService;
use think\Cache;

/**
 * 阶段 5D-2「查询接入与降级」计划：查询路径的熔断器。连续失败达到
 * `config.meili.breaker_threshold` 次后，`config.meili.breaker_cooldown`
 * 秒内 `isOpen()` 恒返回 `true`，调用方（`MeiliSearchGateway`）据此直接
 * 回退 MySQL、不再发起 Meili 请求——这是本阶段「无状态铁律」下唯一允许
 * 的落地方式：状态只进 Valkey，不写节点本地磁盘（同 `AdminAuthService`
 * 登录限流的既有写法：Redis 端一次 Lua 脚本原子完成「计数 + 达阈值即
 * 开熔断」，避免并发请求在计数更新完成前重复触发）。
 *
 * key 不经 `CacheKey`（`app\common\util\CacheKey`）——那套 key 是「按域整体
 * 失效」的领域缓存语义，熔断状态是运行时信号，不是可失效的缓存数据，
 * 同 `AdminAuthService` 的限流计数器一样直接用固定字符串 key。
 *
 * 只做「记账」，不做失败原因判断——`MeiliSearchGateway` 决定什么算一次
 * 「失败」，本类只负责把这个信号原子地转成「熔断开/关」两种状态。
 */
final class MeiliBreaker
{
    private const FAILURES_KEY = 'meili:breaker:failures';

    private const OPEN_KEY = 'meili:breaker:open';

    /**
     * 原子完成「计数 + 首次设置窗口 TTL + 达阈值即开熔断并清零计数」。
     * KEYS[1]=失败计数 key，KEYS[2]=熔断开关 key，ARGV[1]=阈值，
     * ARGV[2]=冷却秒数（同时也是失败计数窗口——计数窗口内不再有新失败，
     * 计数自然过期，不会用很久以前的失败累积出一次误触发的熔断）。
     * 返回 1 表示这次调用刚好把熔断从关变开，返回 0 表示还没到阈值。
     */
    private const RECORD_FAILURE_LUA = <<<'LUA'
        local failures = redis.call('INCR', KEYS[1])
        if failures == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[2])
        end
        if failures >= tonumber(ARGV[1]) then
            redis.call('SET', KEYS[2], '1', 'EX', ARGV[2])
            redis.call('DEL', KEYS[1])
            return 1
        end
        return 0
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Cache $cache,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->store()->get(self::OPEN_KEY) !== null;
    }

    /**
     * 一次成功查询后重置连续失败计数——熔断开关本身不受影响（开关只能靠
     * 冷却期自然过期关闭，成功不能提前解除熔断：熔断期间根本不会真的发起
     * 请求，谈不上"这次成功了"）。
     */
    public function recordSuccess(): void
    {
        $this->store()->delete(self::FAILURES_KEY);
    }

    /**
     * 记一次失败；返回 `true` 表示这次调用让熔断从关变开（供调用方决定要
     * 不要额外记一条"熔断开启"的日志）。
     */
    public function recordFailure(): bool
    {
        $config    = $this->configService->get('meili');
        $threshold = max(1, (int) $config['breaker_threshold']);
        $cooldown  = max(1, (int) $config['breaker_cooldown']);

        $store       = $this->store();
        $failuresKey = $store->getCacheKey(self::FAILURES_KEY);
        $openKey     = $store->getCacheKey(self::OPEN_KEY);

        $tripped = RawRedis::run($store, function (\Redis $handler) use ($failuresKey, $openKey, $threshold, $cooldown): int {
            $result = $handler->eval(
                self::RECORD_FAILURE_LUA,
                [$failuresKey, $openKey, (string) $threshold, (string) $cooldown],
                2,
            );
            if ($result === false) {
                throw new RedisCommandException('Meili 熔断计数写入失败');
            }

            return (int) $result;
        });

        return ((int) $tripped) === 1;
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
