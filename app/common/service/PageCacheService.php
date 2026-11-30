<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\util\ReadWritePolicy;
use app\Request;
use Redis;
use RedisException;
use RuntimeException;
use think\cache\Driver;
use think\facade\Cache;
use think\facade\Log;

/**
 * 页面级缓存读写（阶段 14「SEO、静态化、多域名」计划任务包 14B，v11 取舍 2/3）。
 *
 * 键前缀 `cmsai:page:`，键的组成是本类的安全核心：**规范化域名 + 语言 + 路由 +
 * 规范化后的查询参数白名单 + 是否登录态 + 本次实际使用的模板包**（最后一项为
 * 阶段 18W「多站（站群）能力」计划任务包 18W-3 新增，见下面「模板包分量」
 * 一节）。
 *
 * ## 模板包分量（阶段 18W-3）
 *
 * 站点接入 PC/WAP 服务器端切换后，同一个域名可能按访客设备渲染出两种不同
 * 内容（同域名下 PC 模板与手机模板并存，见 `app\common\service\
 * SitePresentationResolver` 类文档）——如果 key 仍然只有
 * `domain|lang|route|query|auth` 五个分量，PC 与手机访问会互相命中对方的
 * 缓存，产出内容与实际展示的模板对不上。修法是把"本次请求实际会用哪个
 * 模板包"（`$request->activeTemplatePack`，由 `app\common\middleware\
 * PcWapSwitch` 算出）作为 key 的第六个分量。
 *
 * **选"模板包名"而不是"设备类别（PC/WAP 布尔值）"**：两者都能堵住"PC/
 * 手机互相串缓存"这个问题，选模板包名的理由——① 它是 `ThemeRenderer`
 * 实际渲染时读取的同一个值，天然保证"缓存 key 里记的模板"与"实际渲染出
 * 的内容"严格一一对应，不需要再假设"设备类别与模板包是一一对应关系"这个
 * 额外前提；② 更精确：未配置手机模板的站点，功能机 UA 命中 `is_mobile`
 * 判定为真、但因为该站点没有独立手机模板/WAP 域名，实际渲染出的内容与 PC
 * 完全相同——如果 key 分量是"设备类别"，这类访问会被错误地劈成两份互不
 * 复用的缓存条目（不是缓存投毒，但白白浪费缓存槽位与命中率）；用模板包名
 * 则两者天然落到同一个 key，因为它们最终渲染用的确实是同一个模板包。
 * 这条选择理由同步记在
 *  第 6 节。
 *
 * **`html_dir` 并入同一个模板分量（阶段 18W「多站（站群）能力」计划
 * 任务包 18W-5，验收方决定第 4 条）**：`html_dir`（v10 语义见
 * `app\common\util\ThemeRenderer` 类文档）不同，`ThemeRenderer` 实际
 * 读取的 Twig 文件路径也不同，必须体现在 key 里，否则同一个模板包但
 * `html_dir` 不同的两个站点会互相命中对方的页面缓存。做法是**不新增
 * 第七个分量**，而是把 `html_dir` 拼进模板包这同一个字符串分量
 * （见 {@see templateKeyComponent()}）——两者本来就是"同一次
 * `PcWapSwitch` 判定"产出的一对值，天然应该同进同出，拆成两个独立分量
 * 反而要多维护一份"什么时候该看哪个分量"的心智负担。
 *

 * ## 防缓存投毒（取舍 3）
 *
 * 域名分量必须来自 `app\common\service\DomainResolver` 的返回值（经白名单校验
 * 的库内规范值），绝不能是请求头原始 `Host`——本类自己从不读取 `Host`，
 * {@see keyFromRequest()} 只读取 `$request->domainContext['domain']`（由
 * `app\api\middleware\DomainResolve` 写入），domainContext 缺失（如 web/admin
 * 应用未挂该中间件）时直接抛异常，**不回退到请求对象上读取原始 Host 的方法**——这是刻意
 * 设计：一旦允许回退，等于在本类里又长出一条新的 Host 解析逻辑，重新引入
 * 取舍 3 要防的风险（14A 审核遗留要求 2）。
 *
 * ## 查询参数白名单与防缓存 key 膨胀
 *
 * 调用方必须显式传入 `$allowedQueryKeys`（同一路由的合法查询键集合，因路由而
 * 异，不在本类里维护一份全局白名单）。不在白名单内的查询键**一律忽略**，不
 * 进入 key 的任何一部分；值为 `null`/空字符串的键也一并丢弃；保留的键按键名
 * 升序排序后再拼接，保证同一组参数不管请求方传参顺序如何都落到同一个 key。
 *
 * 选择"忽略"而不是"拒绝缓存整个请求"：
 * 1. 白名单外的参数按定义不影响响应内容（否则就该被路由方加入白名单），忽略
 *    它们不会返回错误的缓存内容。
 * 2. 若选择"整请求不缓存"，攻击者只需在合法请求后随手拼接任意垃圾参数
 *    （`?x=1`、`?x=2`……）就能让**每一次**请求都绕开缓存直接打到源站，这是一
 *    个比"缓存 key 膨胀"更直接的拒绝服务面；而"忽略"策略下，白名单**外**的
 *    垃圾参数不管取多少种取值，都会收敛到同一个 key。
 *
 * **残余风险（本类不解决，调用方必须自行处理）**：这条防线只堵住了白名单
 * *外* 的参数。白名单**内**的参数如果本身取值空间无界（典型例子：分页
 * `page`、任意排序字段拼接的游标），key 数量依然会随这类参数的真实取值
 * 线性增长，且这个取值仍然是请求方（可能是攻击者）可控的输入——白名单只
 * 表示"这个参数确实会影响响应内容、需要体现在 key 里"，不表示"这个参数
 * 的取值空间有界"。把无界参数放进白名单前，调用方需要自行钳制上限（例如
 * 深分页直接不缓存、或对 `page` 设一个业务允许的最大值），本类不做也不能
 * 代为判断"多大算合理"。
 *
 * ## 键长上限
 *
 * 拼出的可读 key 超过 {@see self::MAX_KEY_LENGTH}（200 字节）时，改用
 * `cmsai:page:h:<sha256>` 形式（identity 字符串整体做 sha256，64 位十六进制，
 * 长度恒定）。超过上限就换成固定 64 位哈希，避免长路由 + 多个查询参数把单
 * 个 key 撑到不可控长度浪费 Valkey 内存；代价是这类 key 无法从名字反推内容，
 * 可接受——**本类从不依赖 key 的可读性做任何业务判断**，可读形式只是方便人工
 * 用 `redis-cli keys` 之类的工具排障。
 *
 * ## 登录态
 *
 * key 里固定带一位 `auth0`/`auth1` 标记（不是用户 id）：即使将来配置允许对
 * 登录用户也写缓存，登录态与游客态的响应也永远落在不同 key，不会互相污染；
 * 反过来即使配置仍然禁止登录态写缓存，key 也不会因为不同用户 id 而无限增殖
 * （所有登录用户共用同一个"登录态"key 分量，只是这个 key 默认从不被写入）。
 *
 * ## 总开关与登录态默认禁写
 *
 * `page_cache.enabled=false` 时 {@see get()} 恒返回 `null`、{@see put()} 恒
 * 不写（返回 `false`）。`page_cache.disable_for_authenticated`（默认
 * `true`）为真时，{@see put()} 对 `$authenticated=true` 的调用同样不写——
 * 带个性化数据的响应绝不能进共享缓存（越权泄露）。这两个判断都在 `put()`/
 * `get()` 内部做，调用方不需要、也不应该自己重复判断。
 *
 * **关掉 `disable_for_authenticated` 后的后果**：本类的 key 里登录态只是
 * 一位 `auth0`/`auth1` 标记，不是用户 id（见前面「登录态」一节）。这意味着
 * 一旦关掉这个开关，**所有登录用户会共享同一个 `auth1` key**——用户 A 的
 * 请求写入的响应（哪怕带着 A 的用户名、积分、会员到期时间等个性化数据），
 * 用户 B 直接请求同一路由就会读到同一份缓存，是确定性的越权泄露，不依赖
 * 竞态。默认值 `true` 是安全的；这个开关只应该在调用方能保证对应路由响应
 * 内容不含任何个性化数据时才关闭，逐路由确认，不能整站一刀切。
 *
 * ## Valkey 降级语义（阶段 19V-2）
 *
 * {@see get()} 读失败时按「未命中」处理（返回 `null`，与总开关关闭时的
 * 返回值相同）——`PageCacheGate::remember()` 据此直接执行 `$render()`
 * 查库渲染，不阻断请求。{@see put()} 写失败（含标签登记那一段）时静默
 * 放弃、返回 `false`，不影响本次已经渲染好、即将返回给客户端的响应，只
 * 影响"下一次请求能不能命中"。两者都只记一条 warning，不向上抛。
 * `invalidateTag()`/`purgeAll()`（管理端主动失效/清空）不在本次降级范围
 * 内——它们是 admin 显式触发的写操作，Valkey 不可达时继续向上抛，让
 * 调用方明确知道"这次清空没有生效"，而不是悄悄看起来成功了；与
 * `CacheKey::bumpDomain()` 同一处置（详见
 *  第 16 节）。
 */
final class PageCacheService
{
    public const KEY_PREFIX = 'cmsai:page:';

    private const TAG_PREFIX = 'cmsai:pagetag:';

    /** 可读 key 的长度上限（字节），超过则改用哈希形式，见类文档「键长上限」。 */
    private const MAX_KEY_LENGTH = 200;

    /** 标签成员集合的 TTL 相对页面内容 TTL 的额外缓冲秒数，避免标签集合先于内容过期而漏删。 */
    private const TAG_SET_TTL_BUFFER = 60;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<string, mixed> $rawQuery       原始查询参数（如 `$request->get()`）
     * @param array<int, string>   $allowedQueryKeys 本路由认可的查询键白名单，顺序无关
     * @param string                $templatePack     本次实际使用的模板包名（阶段 18W-3，见类文档
     *                                                「模板包分量」一节）；调用方未接入 PC/WAP 切换时
     *                                                传空串，与本参数新增前产出的 key 相比只是多一个
     *                                                恒为空的分量，不影响相对比较（本类"从不依赖 key
     *                                                的可读性做业务判断"，见类文档）
     */
    public function buildKey(
        string $domain,
        string $lang,
        string $route,
        array $rawQuery,
        array $allowedQueryKeys,
        bool $authenticated,
        string $templatePack = '',
    ): string {
        $query    = $this->normalizeQuery($rawQuery, $allowedQueryKeys);
        $queryStr = http_build_query($query);

        $identity = sprintf('%s|%s|%s|%s|auth%d|tpl%s', $domain, $lang, $route, $queryStr, $authenticated ? 1 : 0, $templatePack);
        $suffix   = $identity;

        if (strlen(self::KEY_PREFIX . $suffix) > self::MAX_KEY_LENGTH) {
            return self::KEY_PREFIX . 'h:' . hash('sha256', $identity);
        }

        return self::KEY_PREFIX . $suffix;
    }

    /**
     * 供未来路由/主题接入直接从请求构建 key：域名分量只读
     * `$request->domainContext['domain']`（由 `DomainResolve` 中间件写入的
     * 可信规范值），登录态只读 `$request->authUser`/`UserAuthService`
     * 已解析的结果（前台会员），从不读取请求对象上原始 Host 的读取方法或任何请求头。
     *
     * `$request->domainContext` 为 `null`（未挂 `DomainResolve` 中间件，如
     * web/admin 应用或未来的 web 端渲染入口）时抛出异常，而不是回退到
     * 请求对象上读取原始 Host 的方法——按 14A 审核遗留要求 2，本类不得另起一套 Host
     * 解析逻辑；真要在 web 应用接入，调用方必须先挂载/调用
     * `app\common\service\DomainResolver::resolve()` 把结果写进
     * `domainContext`，本方法只负责"消费"这份已经过白名单校验的结果。
     *
     * @param array<int, string> $allowedQueryKeys
     */
    public function keyFromRequest(
        Request $request,
        string $lang,
        string $route,
        array $allowedQueryKeys,
        bool $authenticated,
    ): string {
        $domainContext = $request->domainContext;
        if ($domainContext === null || $domainContext['domain'] === null) {
            throw new RuntimeException('PageCacheService::keyFromRequest() 需要 $request->domainContext 已由 DomainResolve 中间件写入且解析出非空域名');
        }

        return $this->buildKey(
            $domainContext['domain'],
            $lang,
            $route,
            $request->get(),
            $allowedQueryKeys,
            $authenticated,
            self::templateKeyComponent(
                $request->activeTemplatePack,
                $request->activeHtmlDir,
                app(SitePresentationResolver::class)->adsKeyVariant($domainContext['site_id'] ?? null, $request->activeAdsDir),
            ),
        );
    }

    /**
     * 模板包 + `html_dir` 合并成 `buildKey()` 唯一的第六个分量（阶段
     * 18W-5，类文档「`html_dir` 并入同一个模板分量」一节）：`$htmlDir`
     * 非空时拼成 `{pack}/{html_dir}`，否则就是 `{pack}` 本身——与
     * `html_dir` 新增前"这个分量恒等于模板包名"逐字节一致，只是空
     * `html_dir` 不再单独占位。`$pack`/`$htmlDir` 均为 `null`（未接入
     * `PcWapSwitch` 的调用路径）时按空串处理，同 `buildKey()` 既有的
     * "调用方未接入 PC/WAP 切换时传空串"约定。
     *
     * ：`$adsVariant`（{@see SitePresentationResolver::adsKeyVariant()}）非空时追加 `#ads={目录}`——
     * 手机渲染的广告目录与 PC 不同、模板包与 html 目录却相同时，两者不能共用一份缓存。为空时与改动前逐字节一致。
     */
    public static function templateKeyComponent(?string $pack, ?string $htmlDir, string $adsVariant = ''): string
    {
        $pack    = $pack    ?? '';
        $htmlDir = $htmlDir ?? '';
        $base    = $htmlDir !== '' ? $pack . '/' . $htmlDir : $pack;

        return $adsVariant !== '' ? $base . '#ads=' . $adsVariant : $base;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->configService->get('page_cache')['enabled'];
    }

    public function disableForAuthenticated(): bool
    {
        return (bool) $this->configService->get('page_cache')['disable_for_authenticated'];
    }

    /**
     * `$pageType` ∈ {home, detail, category}，对应 `page_cache` scope 的
     * `ttl_home`/`ttl_detail`/`ttl_category`；未知类型回落 `ttl_detail`。
     * TTL 只是兜底上限（v11 取舍 2），主要失效手段是
     * `PageCacheInvalidator` 按标签精确失效。
     */
    public function ttlFor(string $pageType): int
    {
        $config = $this->configService->get('page_cache');

        return match ($pageType) {
            'home'     => (int) $config['ttl_home'],
            'category' => (int) $config['ttl_category'],
            default    => (int) $config['ttl_detail'],
        };
    }

    /**
     * Valkey 不可达时按「未命中」处理（返回 `null`），`PageCacheGate::
     * remember()` 据此直接走 `$render()` 查库渲染，不阻断请求（阶段
     * 19V-2，类文档「Valkey 降级语义」一节）。
     */
    public function get(string $key): mixed
    {
        if (!$this->isEnabled()) {
            return null;
        }

        try {
            return Cache::store('redis')->get($key);
        } catch (RedisException $e) {
            Log::warning("PageCacheService::get() 读取 Valkey 失败，按未命中处理：key={$key}，" . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<int, string> $tags TTL 到期或 {@see PageCacheInvalidator} 精确失效之前，
     *                                 这个 key 会被这些标签集合各记一份成员
     */
    public function put(string $key, mixed $value, array $tags, bool $authenticated, int $ttlSeconds): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        if ($authenticated && $this->disableForAuthenticated()) {
            return false;
        }

        // #1956：读写分离下页面可能由落后从库渲染；页面缓存与标签集合 TTL
        // 一并钳到 11 分钟，保证脏页面不会被长 TTL 放大。
        $ttlSeconds = ReadWritePolicy::capCacheTtl($ttlSeconds);

        // Valkey 不可达时整段放弃（含标签登记），返回 false（与上面两个
        // "本来就不写"的分支用同一个返回值语义），不阻断响应——渲染结果
        // 已经在调用方手里，写缓存失败只影响"下一次请求能不能命中"，不
        // 影响本次请求（阶段 19V-2，类文档「Valkey 降级语义」一节）。
        try {
            $store = Cache::store('redis');
            if ($store->set($key, $value, $ttlSeconds) === false) {
                throw new RedisCommandException('页面缓存写入失败');
            }

            if ($tags !== []) {
                RawRedis::run($store, fn (Redis $handler) => $this->registerTags($handler, $store, $key, $tags, $ttlSeconds));
            }
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("PageCacheService::put() 写入 Valkey 失败，放弃本次页面缓存写入：key={$key}，" . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @param array<int, string> $tags
     */
    private function registerTags(Redis $handler, Driver $store, string $key, array $tags, int $ttlSeconds): void
    {
        foreach ($tags as $tag) {
            $tagSetKey  = $store->getCacheKey(self::TAG_PREFIX . $tag);
            $desiredTtl = $ttlSeconds + self::TAG_SET_TTL_BUFFER;
            if ($handler->sAdd($tagSetKey, $key) === false) {
                throw new RedisCommandException('页面缓存标签登记失败');
            }

            // 标签集合的过期时间只能延长、不能缩短。同一个标签会被多个 TTL 不同
            // 的 key 共用（例如站长把 ttl_category 从 300 调到 5 后，旧 key 仍按
            // 旧 TTL 存活），若这里对 EXPIRE 不加条件，标签集合会被新写入的短
            // TTL 缩短、先于旧 key 过期；旧 key 因此从标签集合里"掉出去"，
            // invalidateTag() 再也找不到它，只能干等它自己的内容 TTL 到期——
            // 等于让这个 key 永久失去事件驱动失效的能力，违反取舍 2。
            //
            // 没有直接用 phpredis 的 `EXPIRE ... GT` 参数：实测（Valkey 8.1.10 /
            // phpredis 6.3.0）`GT` 把"没有 TTL 的持久 key"当成 TTL = 无穷大，
            // 于是新值永远不会"大于"它，`expire(..., 'GT')` 对刚被 sAdd() 创建、
            // 尚无 TTL 的标签集合恒返回 false、什么也不设置——第一次登记就会把
            // 标签集合变成永不过期的持久 key，比要修的问题更糟。改为显式读现值
            // 再判断：现值为 -1（无 TTL）或小于期望值时才延长，否则保持不变。
            $currentTtl = $handler->ttl($tagSetKey);
            if ($currentTtl === false) {
                throw new RedisCommandException('页面缓存标签过期时间读取失败');
            }
            if ($currentTtl < 0 || $currentTtl < $desiredTtl) {
                if ($handler->expire($tagSetKey, $desiredTtl) === false) {
                    throw new RedisCommandException('页面缓存标签过期时间设置失败');
                }
            }
        }
    }

    /**
     * 精确失效一个标签下登记过的全部 key（不是全量清空，见
     * `PageCacheInvalidator` 类文档「取舍 2」）。返回实际删除的 key 数。
     */
    public function invalidateTag(string $tag): int
    {
        $store     = Cache::store('redis');
        $tagSetKey = $store->getCacheKey(self::TAG_PREFIX . $tag);

        return RawRedis::run($store, static function (Redis $handler) use ($store, $tagSetKey): int {
            /** @var array<int, string>|false $members */
            $members = $handler->sMembers($tagSetKey);
            if ($members === false) {
                throw new RedisCommandException('页面缓存标签成员读取失败');
            }

            $count = 0;
            foreach ($members as $member) {
                $handler->clearLastError();
                $deleted = $store->delete($member);
                if ($deleted === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('页面缓存删除失败：' . $handler->getLastError());
                }
                if ($deleted) {
                    $count++;
                }
            }

            if ($handler->del($tagSetKey) === false) {
                throw new RedisCommandException('页面缓存标签集合删除失败');
            }

            return $count;
        });
    }

    /**
     * 全量清除页面缓存（仅供 `POST /admin/page-cache/purge` 的"全量"模式）。
     * 用 `SCAN` 按前缀匹配再逐个 `DEL`，**不用 `FLUSHDB`/`FLUSHALL`**——仓库
     * 铁律：Valkey 禁止全库清空，且 `cmsai:page:` 之外还有其它域共用同一个
     * Valkey 实例（config 缓存、CacheKey 版本号、SSE 事件窗口等），全量清空
     * 会连带把它们一起清掉。返回实际删除的 key 数。
     */
    public function purgeAll(): int
    {
        $store   = Cache::store('redis');
        $pattern = $store->getCacheKey(self::KEY_PREFIX) . '*';

        return RawRedis::run($store, static function (Redis $handler) use ($pattern): int {
            if ($handler->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY) === false) {
                throw new RedisCommandException('页面缓存扫描选项设置失败');
            }
            $count  = 0;
            $cursor = null;

            do {
                $handler->clearLastError();
                /** @var array<int, string>|false $keys */
                $keys = $handler->scan($cursor, $pattern, 500);
                if ($keys === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('页面缓存扫描失败：' . $handler->getLastError());
                }
                if (is_array($keys) && $keys !== []) {
                    $deleted = $handler->del($keys);
                    if ($deleted === false) {
                        throw new RedisCommandException('页面缓存批量删除失败');
                    }
                    $count += $deleted;
                }
            } while ($cursor);

            return $count;
        });
    }

    /**
     * @param array<string, mixed> $rawQuery
     * @param array<int, string>   $allowedKeys
     *
     * @return array<string, string>
     */
    private function normalizeQuery(array $rawQuery, array $allowedKeys): array
    {
        $out = [];
        foreach ($allowedKeys as $key) {
            if (!array_key_exists($key, $rawQuery)) {
                continue;
            }

            $value = $rawQuery[$key];
            if ($value === null || $value === '') {
                continue;
            }

            $out[$key] = is_scalar($value) ? (string) $value : (string) json_encode($value);
        }

        ksort($out);

        return $out;
    }
}
