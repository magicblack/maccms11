<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\driver\TimeoutAwareRedis;
use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use Redis;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Log;

/**
 * 热点接口的**全站**令牌预算。
 *
 * 姊妹  收紧的是「单个身份短时间内反复请求同一个词」；本类管的是另一种
 * 场景：大量用户同时涌进来，任何一个正常用户都没超自己的额度，但总请求量足以把
 * DB / Meilisearch / PHP-FPM 打满。所以这里只有**全站桶**，
 * 不是逐端点各算各的——逐端点会把「全站上限」变成「上限 × 端点数」，挡不住跨端点洪峰。
 *
 * 桶按用途拆成两个互不挤占的 scope：
 *
 * - `SCOPE_HOTSPOT`（读 `config.search.api_global_rate_*`）：`GET /api/search`、
 *   `/api/search/suggest`、`/api/search/hot` 三条搜索路由共用；
 * - `SCOPE_EVENTS`（读 `config.analytics.global_rate_*`）：只有 `POST /api/events`。
 *
 * 拆桶的原因：埋点洪峰（前端 beacon、批量事件）与搜索流量是两种负载，共用一个桶时
 * 埋点能把搜索一起打成 429；生产排查 2026-11-10 就是 `SCOPE_HOTSPOT` 计数被 events
 * 顶到 8k–10k、把搜索成功量卡死在 3000/分钟。搜索内部仍共用一个桶，理由同上。
 * 每个 scope 从各自的配置组读阈值与窗口，`0` = 该桶关闭。
 *
 * ## 计数方式
 *
 * 固定窗口：窗口序号 = `intdiv(now, window)`，桶 key 里带序号，过窗后自然换桶，
 * 不需要额外清理。一次 Valkey 往返完成「自增 + 首次设 TTL」（Lua，同
 * `ContentVoteService::incrementFixedWindow()` 的写法）；TTL 取两倍窗口，即使
 * `EXPIRE` 那一步没执行到（进程被信号杀死）也不会留下永久计数。
 *
 * ## 降级：fail-open
 *
 * 与 #1840 的按身份限频、`ContentVoteService` 的投票限流（fail-closed）相反，这里
 * **Valkey 不可用一律放行**：本类只为削峰，不是安全边界（防连点由 #1840 负责），
 * Valkey 一次故障把所有热点接口打成 429 会造成比洪峰更糟的可见故障。命令返回
 * `false`、抛 `RedisException`、或桶键被别的写入弄脏成 list/hash（`INCR` 报
 * WRONGTYPE）都按放行处理，只记 warning。
 *
 * 无状态：计数只在 Valkey，不写节点本地磁盘（规范第十章）。
 */
final class ApiGlobalRateLimit
{
    /** 三条搜索路由共用的全站桶（`config.search.api_global_rate_*`）。 */
    public const SCOPE_HOTSPOT = 'hotspot';

    /** `POST /api/events` 独立的全站桶（`config.analytics.global_rate_*`，）。 */
    public const SCOPE_EVENTS = 'events';

    /** 配置缺失时的兜底：与 `ConfigService` 出厂值一致（3000 次 / 60 秒）。 */
    public const DEFAULT_MAX = 3000;

    public const DEFAULT_WINDOW_SECONDS = 60;

    /** events 桶的兜底：与 `ConfigService` 出厂值一致（60000 次 / 60 秒，口径见 #1898）。 */
    public const DEFAULT_EVENTS_MAX = 60000;

    /**
     * scope → 配置来源。`group` 是 `ConfigService` 的配置组，后三项是该组里的键名与兜底值。
     *
     * @var array<string, array{group: string, max_key: string, window_key: string, default_max: int, default_window: int}>
     */
    private const SCOPES = [
        self::SCOPE_HOTSPOT => [
            'group'          => 'search',
            'max_key'        => 'api_global_rate_max',
            'window_key'     => 'api_global_rate_window_sec',
            'default_max'    => self::DEFAULT_MAX,
            'default_window' => self::DEFAULT_WINDOW_SECONDS,
        ],
        self::SCOPE_EVENTS => [
            'group'          => 'analytics',
            'max_key'        => 'global_rate_max',
            'window_key'     => 'global_rate_window_sec',
            'default_max'    => self::DEFAULT_EVENTS_MAX,
            'default_window' => self::DEFAULT_WINDOW_SECONDS,
        ],
    ];

    private const KEY_PREFIX = 'api:global_rate:';

    /**
     * `KEYS[1]`=桶 key，`ARGV[1]`=TTL 秒数。返回自增后的计数。
     * TTL 只在第一次（计数为 1）设置，不重复续期。
     */
    private const INCR_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 消费一次预算；超限抛 429（`Retry-After` = 当前窗口剩余秒数）。
     *
     * @throws ApiException too_many_requests
     */
    public function assertAllowed(string $scope): void
    {
        $decision = $this->consume($scope);

        if (!$decision['allowed']) {
            throw new ApiException(
                ErrorCode::TooManyRequests,
                null,
                ['Retry-After' => (string) $decision['retry_after']],
            );
        }
    }

    /**
     * 消费一次预算，不抛异常（测试与需要自己决定降级行为的调用方用）。
     *
     * @param int|null $now 当前时间戳；`null` 取 `time()`（测试注入固定时刻用）
     *
     * @return array{allowed: bool, retry_after: int, count: int} `retry_after` 为当前窗口剩余秒数
     *                                                               （至少 1）；放行时也给出，供调用方记录
     */
    public function consume(string $scope, ?int $now = null): array
    {
        $now ??= time();

        if (!isset(self::SCOPES[$scope])) {
            throw new \InvalidArgumentException("未知的全站预算 scope：{$scope}");
        }

        $source = self::SCOPES[$scope];
        $config = $this->configService->get($source['group']);
        $max    = max(0, (int) ($config[$source['max_key']] ?? $source['default_max']));

        // 0 = 关闭：一次 Valkey 都不触达。
        if ($max === 0) {
            return ['allowed' => true, 'retry_after' => 0, 'count' => 0];
        }

        $window = max(1, (int) ($config[$source['window_key']] ?? $source['default_window']));
        $bucket = intdiv($now, $window);
        $key    = self::bucketKey($scope, $window, $now);
        $ttl    = $window * 2;
        $store  = $this->cache->store('redis');

        // 本请求已经判定过 Valkey 不可用（`TimeoutAwareRedis` 的请求级短路）：不再打网络，
        // 直接放行，避免每个热点请求都白等一次 read_timeout（「N × read_timeout」）。
        if ($store instanceof TimeoutAwareRedis && $store->isUnavailableThisRequest()) {
            return ['allowed' => true, 'retry_after' => 0, 'count' => 0];
        }

        try {
            $full = $store->getCacheKey($key);

            /** @var int $count */
            $count = RawRedis::run($store, static function (Redis $handler) use ($full, $ttl): int {
                $handler->clearLastError();
                $result = $handler->eval(self::INCR_LUA, [$full, (string) $ttl], 1);
                if ($result === false) {
                    // 脏键（WRONGTYPE）等命令级失败也走这里：phpredis 的 eval 失败只返回
                    // false，把原因放在 lastError 里，不会抛异常。
                    throw new RedisCommandException('热点预算计数失败：' . ($handler->getLastError() ?? '未知原因'));
                }

                return (int) $result;
            });
        } catch (RedisException|RedisCommandException $e) {
            // 命令级失败（典型是桶键被写成 list/hash，`INCR` 报 WRONGTYPE）留下的脏键没有
            // TTL，不清掉的话这个窗口内每次都会失败、预算形同关闭。只对命令级失败做一次
            // best-effort `DEL`；`RedisException`（Valkey 不可用）不再打第二次网络。
            if ($e instanceof RedisCommandException) {
                $this->forgetDirtyBucket($store, $key);
            }

            Log::warning("ApiGlobalRateLimit::consume() Valkey 不可用，本次放行（fail-open）：scope={$scope}，" . $e->getMessage());

            return ['allowed' => true, 'retry_after' => 0, 'count' => 0];
        }

        return [
            'allowed'     => $count <= $max,
            'retry_after' => max(1, ($bucket + 1) * $window - $now),
            'count'       => $count,
        ];
    }

    /**
     * 删掉被写脏的桶键；失败只记 warning，不影响本次放行。
     */
    private function forgetDirtyBucket(Driver $store, string $key): void
    {
        try {
            $full = $store->getCacheKey($key);
            RawRedis::run($store, static fn (Redis $handler): mixed => $handler->del($full));
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("ApiGlobalRateLimit::consume() 删除脏桶键失败，等人工清理：key={$key}，" . $e->getMessage());
        }
    }

    /**
     * 固定窗口的桶 key（不含缓存前缀）。`public` 供测试清理/断言用：
     * `resetDbState()` 会 `flushDB`，但同一用例内多次请求要落在同一个桶上，测试需要自己算 key。
     */
    public static function bucketKey(string $scope, int $windowSeconds, ?int $now = null): string
    {
        $windowSeconds = max(1, $windowSeconds);
        $now ??= time();

        return self::KEY_PREFIX . $scope . ':' . intdiv($now, $windowSeconds);
    }
}
