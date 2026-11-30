<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\cache\RequestLocalCache;
use Redis;
use RedisException;
use think\Cache;
use think\facade\Log;

/**
 * 缓存 key 与整域失效（规范第十章、计划决策 7）。
 *
 * key 格式：<domain>:v<ver>:<lang>:<rest>；语言无关数据 <lang> 段写 `_`。
 * <ver> 取自 Valkey 计数器 cachever:<domain>，整域失效 = 该计数 +1。
 * store 统一 redis（config/cache.php），全局前缀 `cmsai:` 由框架自动加。
 *
 * ## Valkey 降级语义（阶段 19V-2，承接 18W-3b/19V 的既有降级收口）
 *
 *  第 15.4 节记录了修复前的
 * 真实故障：`currentVersion()` 裸读 Valkey、没有任何 try/catch，`GET /`/
 * `GET /vod/1` 这类前台页面在 `docker pause` Valkey 后一路冒泡成 500——
 * `grep -rln CacheKey app` 命中 40+ 个 service，几乎全部内容域都经它拼
 * 缓存 key，属于全站范围的公共基础设施故障。
 *
 * **`currentVersion()` 的降级**：读失败（`RedisException`，含 18H/19V 已经
 * 建立的「本请求内已知不可用」短路抛出）时记一条 warning，返回安全版本号
 * `1`——**不新增「版本未知」这第三种状态**，复用 key 缺失时既有的默认值
 * 语义（`$ver === null ? 1 : (int) $ver`），理由：
 *
 * 1. **本类的读路径本身从不写 Redis**（见 `currentVersion()` 原有文档
 *    「纯读路径」一节，这条约束在降级分支下同样成立）——真正建立版本号
 *    基线的只有 `bumpDomain()` 的 `SETNX`。也就是说，不管降级分支返回
 *    什么数字，都不会被写回 Valkey，Valkey 恢复后 `currentVersion()`
 *    立刻重新读到真实值，不受这次降级返回值污染，"版本号仍以 Valkey 为
 *    准"这条不是靠额外代码保证的，是既有只读设计的自然推论。
 * 2. **配合 {@see get()}/{@see put()} 同一次降级窗口内也不写缓存**：
 *    `make()` 用安全版本号拼出的 key 去调 `get()` 会立即被同一个已判定
 *    不可用的连接短路失败（返回 `null`，视为未命中），调用方按「未命中→
 *    查库」的既定流程直接查库返回；查完之后想 `put()` 回写同样会被短路
 *    失败、静默放弃。整个降级窗口内**没有任何写入**落到 Valkey，因此
 *    无论安全版本号选哪个数字，都不存在"用错误版本号写入了一条缓存，
 *    Valkey 恢复后这条缓存的内容对不上真实版本号"的风险——待写入的动作
 *    根本没有发生过。
 * 3. 选 `1` 而不是一个新的哨兵值（如 `0`/`-1`），是因为**没有必要新增
 *    一种状态**："真的没 bump 过（合法值 1）"与"这次没读到（降级值
 *    1）"两者在降级窗口内产生的 key 完全等价，都只会被同一次未命中→
 *    查库→（尝试但失败的）写入路径处理，不需要调用方额外分支。
 *
 * **{@see get()}/{@see put()}：把「读缓存→未命中查库→回写」这条链路里
 * 「读/写缓存」两步的降级逻辑收在公共层**（规范要求：缓存读写路径在
 * Valkey 不可用时应退化为「直接查库、不回写」，优先在公共层统一处理，
 * 不要逐个 service 打补丁）。`app/common/service/*PublicService`/
 * `*CounterService` 等 40 余个内容域 service 此前各自直接
 * `Cache::store('redis')->get($key)`/`->set($key, $value, $ttl)`，同样
 * 没有任何 try/catch——即使 `currentVersion()` 本身已经降级不再抛异常，
 * 这两行仍会在同一个「本请求内已知不可用」的连接上再发一次命令、被
 * `TimeoutAwareRedis::guarded()` 短路抛出，一样把 500 从 `CacheKey`
 * 挪到调用方，问题不会消失。`get()`/`put()` 把这两步的 try/catch 迁进
 * 本类：`get()` 读失败按「未命中」处理（返回 `null`，与 key 真的不存在
 * 时的返回值相同，调用方不需要新增分支）；`put()` 写失败静默放弃（不
 * 阻断响应），两者都只记 warning 日志，不向上抛。
 *
 * **不在本类处理的两类**（各自的处置见
 *  第 16 节）：
 *
 * - `bumpDomain()`（整域失效，写路径，`VodService`/`ArtService` 等内容
 *   写操作与 `php think cache:bump-shapes`/`config:cache-bump` 两个发布
 *   命令的调用点）——本次任务只处理"前台读路径"，`bumpDomain()` 是
 *   admin 写操作/部署命令触发的，失败时继续向上抛（部署命令借此在
 *   Valkey 不可用时明确失败，而不是悄悄"看起来成功了"），不在本包改动
 *   范围内，第 16 节如实记录为已知裸读点。
 * - 安全相关的读取（限流/IP 封禁/验证码/一次性令牌/支付回调幂等等）——
 *   这些不经过本类，各自有独立的 fail-open/fail-closed 论证，本包只做
 *   审计，不改变语义，见第 16 节安全审计表。
 */
final class CacheKey
{
    private const VERSION_PREFIX = 'cachever:';

    /**
     * 本容器实例内各域 `bumpDomain()` 成功次数。
     *
     * 给「请求内备忘」的读取路径一个**零往返**的失效信号：同一实例上 `bumpDomain()`
     * 之后，基于这份计数做的备忘立即判定过期，不必再读一次 Valkey 版本号
     * （`make()` 每次要一次 `currentVersion()` GET，正是 #1808 要消掉的往返之一）。
     *
     * **进程级**（`static`）而不是实例级：同一进程里可能有多个容器（`dispatchRequest()`
     * 每请求新建 `App`，测试里常出现「旧容器的 service 读、新容器的请求写」），实例级
     * 计数会让旧容器里的备忘漏掉新容器刚做的 `bumpDomain()`。计数只增不减，放大失效
     * 只会多一次重读、**不会**让任何读取变旧，因此跨容器/跨请求共享是安全的
     * （php-fpm 常驻 worker 里也只是一串单调计数，按域封顶几十项）。
     *
     * 跨**进程**（其他节点/其他 worker 写的配置）仍然不可见——这是「失效边界 = 请求
     * 边界」的既定取舍：容器每请求重建，其他进程写的配置由下一个请求的第一次读取看到。
     *
     * @var array<string, int>
     */
    private static array $bumpSeq = [];

    /**
     * L0 请求内备忘：未注入时按容器单例取（`AppService` 绑定），
     * 保证同一请求内所有 `CacheKey` 实例共用一份备忘。
     */
    private ?RequestLocalCache $localCache;

    public function __construct(private readonly Cache $cache, ?RequestLocalCache $localCache = null)
    {
        $this->localCache = $localCache;
    }

    /**
     * 该域在本进程内被 `bumpDomain()` 成功递增的次数，见 {@see self::$bumpSeq}。
     *
     * 只读内存，不触达 Valkey；`ThemeDisplayConfigService` 这类「请求内备忘」
     * 用它判断备忘是否已被同请求的写操作作废。
     */
    public function bumpSeq(string $domain): int
    {
        return self::$bumpSeq[$domain] ?? 0;
    }

    public function make(string $domain, string $lang, string $rest): string
    {
        $lang = $lang === '' ? '_' : $lang;

        return sprintf('%s:v%d:%s:%s', $domain, $this->currentVersion($domain), $lang, $rest);
    }

    /**
     * 一次 `MGET` 读多个域的当前版本号，供「缓存结果跨多个内容域」的调用方拼进 key
     * （：搜索结果缓存要随被搜内容域的 `bumpDomain()` 失效，同 v10
     * `clearListCache()` 作废带 `wd` 的列表缓存）。一次往返，不随域数叠加 `read_timeout`。
     *
     * 纯读、不写回，缺失按 1，同 {@see currentVersion()}；读失败时整组按 1 兜底并记 warning
     * （降级窗口内 `get()`/`put()` 同样短路，不会用兜底版本号写入缓存，见类文档）。
     *
     * @param array<int, string> $domains
     *
     * @return array<string, int> 域名 => 版本号，顺序同入参
     */
    public function versions(array $domains): array
    {
        if ($domains === []) {
            return [];
        }

        $store = $this->store();
        $keys  = array_map(static fn (string $domain): string => $store->getCacheKey(self::VERSION_PREFIX . $domain), $domains);

        try {
            $raw = RawRedis::run($store, static function (Redis $handler) use ($keys): mixed {
                return $handler->mget($keys);
            });
        } catch (RedisException|RedisCommandException $e) {
            Log::warning('CacheKey::versions() 读取 Valkey 失败，按安全版本号 1 拼 key（不写回）：domains=' . implode(',', $domains) . '，' . $e->getMessage());
            $raw = [];
        }

        // MGET 按入参顺序返回，缺失项为 false
        $values   = is_array($raw) ? array_values($raw) : [];
        $versions = [];
        foreach (array_values($domains) as $i => $domain) {
            $value             = $values[$i] ?? null;
            $versions[$domain] = is_numeric($value) ? (int) $value : 1;
        }

        return $versions;
    }

    /**
     * 供 40 余个内容域 service 替换裸 `Cache::store('redis')->get($key)`——
     * Valkey 不可达时按「未命中」处理（返回 `null`），调用方沿用既有的
     * 「未命中→查库」分支，不需要新增判断。与 key 真的不存在时的返回值
     * （同样是 `null`）无法区分，这是有意为之：调用方本来就不关心"未命中"
     * 是因为 key 不存在还是因为读取失败，两种情况下正确的行为完全一致
     * （查库）。类文档「Valkey 降级语义」一节有完整推理。
     */
    public function get(string $key): mixed
    {
        // ：同一请求内同一条 key 的重复读取走 L0（1 秒硬上限），
        // 「未命中」也一并备忘——首页请求里同一个 url_rule 配置 key 读 506 次、
        // 每次都真的不存在时，备忘同样能把这 506 次收敛成 1 次。
        return $this->localCache()->remember(
            'get:' . $key,
            $this->bumpSeq(self::domainOf($key)),
            function () use ($key): mixed {
                try {
                    return $this->store()->get($key);
                } catch (RedisException $e) {
                    Log::warning("CacheKey::get() 读取 Valkey 失败，按未命中处理，交由调用方直接查库：key={$key}，" . $e->getMessage());

                    return null;
                }
            },
        );
    }

    /**
     * 读缓存但绕过 L0 请求内备忘：单飞等待方必须在赢家写完缓存后立刻看到它，
     * 而 {@see get()} 会把等待方抢锁前读到的那次「未命中」记住 1 秒（`RequestLocalCache` 的硬上限）。
     * 降级口径与 {@see get()} 相同（读失败按未命中）。
     */
    public function getFresh(string $key): mixed
    {
        try {
            return $this->store()->get($key);
        } catch (RedisException $e) {
            Log::warning("CacheKey::getFresh() 读取 Valkey 失败，按未命中处理：key={$key}，" . $e->getMessage());

            return null;
        }
    }

    /**
     * 供 40 余个内容域 service 替换裸 `Cache::store('redis')->set(...)`——
     * Valkey 不可达时静默放弃回写，不阻断响应；不重试（重试注定在同一个
     * 已判定不可用的连接上再次失败，等于白等一次读超时）。
     */
    public function put(string $key, mixed $value, int $ttl): void
    {
        // #1956：开启读写分离后，任何内容缓存都可能是从库读出的脏数据；
        // 统一把 TTL 钳到 11 分钟，避免长 TTL 放大复制延迟。
        $ttl = ReadWritePolicy::capCacheTtl($ttl);

        try {
            if ($this->store()->set($key, $value, $ttl) === false) {
                throw new RedisCommandException('内容缓存写入失败');
            }
            //  审核 P2：写成功后立即作废本请求内该 key 的 L0 备忘。
            // `get()` 把未命中也备忘（见上面的类文档），若 write 后不作废，
            // 任何「写完立刻读」的调用点都会在 1 秒内读到备忘里的旧值/null。
            // 写失败时不动 L0：Valkey 里的值没变，备忘仍然与之一致。
            $this->localCache()->forget('get:' . $key);
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("CacheKey::put() 写入 Valkey 失败，放弃回写，不影响本次返回结果：key={$key}，" . $e->getMessage());
        }
    }

    /**
     * 整域失效：版本号 +1，返回新版本号。
     *
     * 不能写成「先 has() 判断存在与否，缺失就 set(1) 否则 inc()」——两个并发
     * bumpDomain() 都可能在缺失分支同时判断为「不存在」，都各自 set(1)，
     * 结果两次调用都返回 1，一次递增被丢失；更麻烦的是这个 1 会跟 make()/
     * currentVersion() 在 key 缺失时兜底返回的默认版本号 1 撞上，等于「刚 bump
     * 过」和「从没 bump 过」在缓存 key 里变成同一个版本号，整域失效形同没生效
     * （审核 P2 决议第 12 条）。改成 SETNX 建立基线 1（谁建立无所谓，天然幂等）
     * 后一律 INCR：并发的多个调用各自都会拿到互不相同、且必然 ≥ 2 的新版本号，
     * 永远不会跟「缺失时默认的 1」撞车。
     */
    public function bumpDomain(string $domain): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey(self::VERSION_PREFIX . $domain);

        $version = RawRedis::run($store, static function (Redis $handler) use ($prefixedKey): int {
            $handler->clearLastError();
            $initialized = $handler->setnx($prefixedKey, 1);
            if ($initialized === false && $handler->getLastError() !== null) {
                throw new RedisCommandException('缓存版本号初始化失败：' . $handler->getLastError());
            }

            $version = $handler->incr($prefixedKey);
            if ($version === false) {
                throw new RedisCommandException('缓存版本号递增失败');
            }

            return (int) $version;
        });

        // ：成功递增后同步本进程内的备忘失效信号（见 $bumpSeq），在返回值之前做，
        // 调用方拿到的 `$version` 与 `bumpSeq()` 自增后的状态一致。
        self::$bumpSeq[$domain] = (self::$bumpSeq[$domain] ?? 0) + 1;

        return (int) $version;
    }

    /**
     * 纯读路径，不写 Redis（审核第二轮 P2 决议第 6 条）：旧实现在版本号缺失
     * 时顺手 `set($key, 1)`，如果这次 get() 读到 null 的时间点恰好夹在另一个
     * 并发 bumpDomain()（SETNX 1 + INCR）中间——bumpDomain() 已经把值变成 2，
     * 这里的 set(1) 会原样覆盖回去，把刚 bump 出来的新版本号打回去。缺失时
     * 只在内存里当 1 用，不落 Redis；真正需要建立基线的地方只有
     * bumpDomain() 的 SETNX。
     */
    private function currentVersion(string $domain): int
    {
        // ：L0 备忘。`cachever:config` 在一次首页请求里被读 713 次
        // （每个 service 各自的 `make()`），本进程内该域还没有 `bumpDomain()`
        // 时值不可能变，备忘把 713 次 Valkey GET 收敛成 1 次。
        return (int) $this->localCache()->remember(
            'ver:' . $domain,
            $this->bumpSeq($domain),
            function () use ($domain): int {
                try {
                    $ver = $this->store()->get(self::VERSION_PREFIX . $domain);
                } catch (RedisException $e) {
                    Log::warning("CacheKey::currentVersion() 读取 Valkey 失败，按安全版本号 1 拼 key（不写回，恢复后以 Valkey 为准，见类文档）：domain={$domain}，" . $e->getMessage());

                    return 1;
                }

                return $ver === null ? 1 : (int) $ver;
            },
        );
    }

    /**
     * 从缓存 key 里取域名段（`<domain>:v<ver>:<lang>:<rest>` 的第一段），
     * 供 L0 备忘判断该用哪个域的 `bumpSeq()` 作失效信号。格式不符时返回
     * 空串（`bumpSeq('')` 恒为 0，等于「只按 1 秒过期」）。
     */
    private static function domainOf(string $key): string
    {
        $pos = strpos($key, ':');

        return $pos === false || $pos === 0 ? '' : substr($key, 0, $pos);
    }

    private function localCache(): RequestLocalCache
    {
        return $this->localCache ??= app(RequestLocalCache::class);
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
