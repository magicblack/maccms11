<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use app\common\util\DomainNormalizer;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 多域名解析（阶段 14「SEO、静态化、多域名」计划任务包 14A，v11 取舍 3：
 * `Host` 头不可信）。
 *
 * 输入原始 `Host`（未经任何信任处理的请求头原文），输出：
 * - `domain`：白名单命中时是 **`domain` 表里那一行的 `domain` 列值**（库里
 *   的归一化值），未命中时是**主域**（`ConfigService` `site` scope 的
 *   `url` 键解析出的 host，同样过一遍 `DomainNormalizer`）——两种情况下
 *   都绝不是调用方传入的原始 `$rawHost`，即便字符串看起来完全一样也要走
 *   一遍这个类重新取值，防止把伪造 `Host` 头间接拼进下游生成的 URL 或
 *   缓存 key（缓存投毒）。
 * - `bind_type` / `bind_id`：命中行的绑定信息；未命中时固定
 *   `bind_type=site`、`bind_id=null`（视为退回站点主域）。
 * - `site_id`（阶段 18W「多站（站群）能力」计划任务包 18W-3 新增）：
 *   `bind_type` 为 `site`/`mobile` 时等于 `bind_id`（可能仍是 `null`，
 *   代表未关联具体站点、即默认站点）；`bind_type` 为 `type`/`topic` 时
 *   恒为 `null`（那两种类型的 `bind_id` 指向 `type`/`topic` 表，不是
 *   `site` 表）。未命中白名单时同样是 `null`。下游据此决定读全局
 *   `ConfigService`（`site_id=null`）还是 `site` 表的具体一行（设计文档
 *   第 5 节）。
 * - `is_mobile`：`bind_type === 'mobile'` 时为 `true`，其余为 `false`（不
 *   单独建列，纯派生值）。
 * - `matched`：请求 `Host` 是否真的命中白名单；`false` 表示已回落主域，
 *   下游（14B 页面缓存/14C SEO）据此决定是否要额外标注这次访问用的是
 *   非白名单域名。
 *
 * ## 防缓存投毒
 *
 * 返回值只来自两个可信来源：`domain` 表（经白名单查询）与 `ConfigService`
 * 的 `site.url`（站长后台配置）。`$rawHost` 只用作**内存中**一次性的 map
 * 查找键，从不落进任何缓存 key、任何 SQL、任何返回值。
 *
 * ## 防缓存 key 膨胀
 *
 * 若按"每个被请求过的 Host"各开一条缓存 key，攻击者可以用无穷多不同的
 * 伪造 `Host` 头把 Valkey 撑爆（即使先归一化+限长+字符白名单，可枚举的
 * 合法域名字符串空间依然大到能当作攻击面）。本类的解法是**只缓存一整份
 * 白名单**（`domain` 表当前全部 `status=1` 的行，序列化成 `域名 => 行`
 * 的 map），缓存 key 固定为一个，与请求 `Host` 无关；命中判断在内存里对
 * 这份 map 做查找，不再单独为查找结果开缓存 key。白名单行数由后台管理员
 * 维护，规模可控，不受请求方输入影响——这是"崩溃"与"平"两种设计里更
 * 简单的一种，选它是因为多域名站点的白名单规模天然是运营量级（几条到
 * 几十条），没有必要为単个 Host 的解析结果单独开销一个 key。
 *
 * 缓存失效：`domain` 表任何写操作（`DomainService` 的 create/update/
 * delete/updateStatus 四个入口）之后调用 `invalidate()`，即
 * `cacheKey->bumpDomain('domain_resolve')`，整份白名单缓存的版本号 +1，
 * 下次 `resolve()` 时 `make()` 算出的 key 已经是新版本，自然读不到旧
 * 缓存，不需要遍历删除旧 key（同 `CacheKey` 类文档的既定用法）。
 *
 * ## Valkey 降级语义（阶段 18H「降级韧性收尾」H4）
 *
 * `loadWhitelist()` 原先裸调 `Cache::store('redis')->get()`，Valkey 不可达
 * 时直接抛异常——`app\api\middleware\DomainResolve` 是 api 应用的全局
 * 中间件，覆盖**全部** api 请求，这意味着 Valkey 一挂，所有 api 流量
 * （含未登录只读接口）全部 500，比"降级"严重得多。
 *
 * **修法：降级到直接查库**（`Db::name('domain')->where('status', 1)`），
 * 查库也失败才谈"放行"还是"拒绝"的取舍。
 *
 * **查库也失败时的选择：等价于"域名表当前没有任何行"，即退回主域**（`resolve()`
 * 既有的"未命中白名单"分支：`domain=mainDomain()`、`bind_type='site'`、
 * `bind_id=null`、`matched=false`），不是新发明一种"拒绝"响应。理由——
 * 这里**不采用**计划里"按拒绝处理"的倾向，是经过反驳的、有依据的选择，
 * 不是图省事：
 *
 * 1. **`loadWhitelist()` 的返回值从来不是访问控制意义上的"白名单"**，
 *    全仓 grep 确认：`domainContext`/`bind_type` 只喂给
 *    `PageCacheService`（缓存 key 的域名段）、`SeoMetaService`/
 *    `RobotsService`/`SitemapBuildService`（canonical/robots/sitemap 按域
 *    差异化输出）——没有任何一处读到 `matched=false` 或某个
 *    `bind_type` 就返回 403/拒绝请求。真正的"拒绝"语义（如
 *    `IpBlockService`）会直接终止请求；这里最坏后果只是"这次请求被当成
 *    访问主域处理，SEO/缓存 key 用主域口径"，是内容路由 fallback，不是
 *    安全边界失守。计划里"白名单是安全边界，因此要拒绝"这个前提本身
 *    在当前代码里不成立——如果确实需要把它变成安全边界，那是另一个
 *    功能性任务包要做的事，不属于本次"止血式"降级收口。
 * 2. **"拒绝"在现有架构里没有自然落点**：`resolve()`/`loadWhitelist()`
 *    只返回数据，从不构造 HTTP 响应；要实现"两处都挂就 403"需要新发明一条
 *    "域名解析失败即拒绝"的响应通路（`DomainResolve` 中间件捕获特定异常
 *    并短路 `$next()`），这是在一个降级收口任务包里新增一种此前不存在的
 *    访问控制机制，扩大了改动范围，且没有测试过的场景（两个依赖同时挂）
 *    覆盖不到真正需要拒绝的攻击场景——能让 Valkey 和 MySQL 同时不可达的
 *    攻击者，此时全站其它依赖 MySQL 的功能本来就已经不可用，新增的拒绝
 *    分支不会挡住任何本来能得逞的行为。
 * 3. **退回主域完全复用 `resolve()` 已经存在、已经被测试覆盖的"未命中"
 *    分支**，不新增代码路径——`$rawHost` 本身从未参与查询或拼接（类文档
 *    「防缓存投毒」一节），退回主域不会把不可信的原始 Host 泄漏进任何
 *    输出。
 *
 * 两次失败分别记不同级别日志：Valkey 失败降级到查库记 `warning`（预期内
 * 的降级，不需要立即介入）；查库也失败记 `error`（意味着 MySQL 同时不可
 * 达，是更严重的信号，其它依赖 MySQL 的功能这时大概率也已经不可用）。
 */
final class DomainResolver
{
    private const CACHE_TTL = 300;

    /**
     * 阶段 19K「整体缓存结构化数组」收口：`loadWhitelist()` 缓存命中分支对
     * 每条白名单记录的缺键兜底默认值（不含 `domain`——那一列的安全默认值
     * 就是这条记录在 map 里的键本身，见 `loadWhitelist()`）。`bind_type`
     * 缺键按 `site` 处理，与 `resolve()`/`canonicalDomain()` 未命中白名单
     * 时的回落值一致（既不是 `mobile` 也不触发任何特殊绑定分支，是最保守
     * 的取值）；`bind_id` 缺键按 `null` 处理（无绑定对象）。
     *
     * @var array{bind_type: string, bind_id: ?int}
     */
    private const WHITELIST_ROW_SAFE_DEFAULTS = [
        'bind_type' => 'site',
        'bind_id'   => null,
    ];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool}
     */
    public function resolve(string $rawHost): array
    {
        $normalized = DomainNormalizer::normalize($rawHost);

        if ($normalized !== null) {
            $whitelist = $this->loadWhitelist();
            if (isset($whitelist[$normalized])) {
                $row    = $whitelist[$normalized];
                $bindId = $row['bind_id'] !== null ? (int) $row['bind_id'] : null;

                return [
                    'domain'    => $row['domain'],
                    'bind_type' => $row['bind_type'],
                    'bind_id'   => $bindId,
                    'site_id'   => $this->siteIdFromBind($row['bind_type'], $bindId),
                    'is_mobile' => $row['bind_type'] === 'mobile',
                    'matched'   => true,
                ];
            }
        }

        return [
            'domain'    => $this->mainDomain(),
            'bind_type' => 'site',
            'bind_id'   => null,
            'site_id'   => null,
            'is_mobile' => false,
            'matched'   => false,
        ];
    }

    /**
     * `site_id`（阶段 18W「多站（站群）能力」计划任务包 18W-3「请求识别与
     * 站点模板落地」，设计文档第 4 节公式）：只有 `bind_type=site`/`mobile`
     * 时 `bind_id` 才代表"归属哪个 `site.id`"——`type`/`topic` 两种绑定
     * 类型的 `bind_id` 指向的是 `type`/`topic` 表，不是 `site` 表，必须
     * 排除，否则会把一个分类/专题 id 误当成站点 id 喂给下游。
     */
    private function siteIdFromBind(string $bindType, ?int $bindId): ?int
    {
        return in_array($bindType, ['site', 'mobile'], true) ? $bindId : null;
    }

    /**
     * `domain` 表任一写入点（create/update/delete/updateStatus）之后必须
     * 调用，使白名单缓存立即失效。
     */
    public function invalidate(): void
    {
        $this->cacheKey->bumpDomain('domain_resolve');
    }

    /**
     * 主站规范域名（阶段 14「SEO、静态化、多域名」计划任务包 14C，v11
     * 取舍 7：移动端/分类/专题绑定域访问同一套内容时，`canonical` 必须
     * 始终指向主域，不是当前访问命中的域）。
     *
     * 与 `resolve()` 的核心区别：**不依赖任何请求 Host**——本方法用于
     * 队列任务（`sitemap:build` 没有请求上下文）与"当前命中域并非主域"
     * 两种场景，因此优先在白名单里找 `bind_type=site` 的那一行；找不到
     * （站长从未在 `domain` 表登记主站域名，只在别处配置了 `site.url`）
     * 时回落到 {@see mainDomain()}，与 `resolve()` 未命中白名单时的回落
     * 完全一致。
     *
     * **`$siteId`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站
     * SEO 集成、预热与推送按站点扇出」新增）**：
     *
     * - `null`（默认，省略即可）：行为与本方法新增此参数前**逐字节
     *   一致**——取白名单里第一条 `bind_type=site` 的行，**不按 `bind_id`
     *   过滤**。已知限制（继承自 18W-1，本包不修）：真实多站场景下，如果
     *   白名单里已经存在其它具体站点的 `bind_type=site` 行，且它们排在
     *   默认站点自己的别名域名之前，本方法在"不传 `$siteId`"这个调用
     *   形态下可能返回**另一个站点**的域名，而不是默认站点自己的域名。
     *   这个歧义在"只有一个默认站点、`bind_id` 恒为 `NULL`"的零配置场景
     *   下不存在（此时白名单里不可能出现其它 `bind_id` 取值），因此不
     *   影响零配置回归；本包（18W-5）明确要求"`null` 时行为与今天完全
     *   一致，不破坏现有调用方"，不在这次改动里顺带修正这个歧义——真正
     *   需要"默认站点自己的域名"的调用方应当传 `null` 的同时确保自己
     *   处理的就是默认站点场景（如 `SeoMetaService` 只在
     *   `domainContext['site_id'] === null` 时才落到这一支，见该类
     *   文档），或者等未来专门任务包收口这个歧义。
     * - 非 `null`：精确匹配 `bind_type=site AND bind_id=$siteId` 的第一条
     *   命中；找不到时返回 `null`（不回落 {@see mainDomain()}——那是
     *   "根本没有 `domain` 表登记、只能靠 `site.url` 兜底"的默认站点专属
     *   语义，具体站点没有绑定域名就是"这个站点目前访问不到"，不应该被
     *   误报成默认站点的域名）。
     */
    public function canonicalDomain(?int $siteId = null): ?string
    {
        if ($siteId !== null) {
            foreach ($this->loadWhitelist() as $domain => $row) {
                if ($row['bind_type'] === 'site' && $row['bind_id'] === $siteId) {
                    return $domain;
                }
            }

            return null;
        }

        foreach ($this->loadWhitelist() as $domain => $row) {
            if ($row['bind_type'] === 'site') {
                return $domain;
            }
        }

        return $this->mainDomain();
    }

    /**
     * 移动端域名（`bind_type=mobile` 的白名单行），供 14C `GET /api/seo/
     * meta` 拼 `alternate` 用。没有登记时返回 `null`（站点未启用独立移动
     * 端域名，不标注 alternate）。多条 mobile 绑定属于运营配置异常，本
     * 方法只取第一条命中的，不做去重/优先级裁决。
     *
     * **`$siteId`（阶段 18W-5 新增）**：`null` 时行为与新增此参数前逐
     * 字节一致（不按 `bind_id` 过滤，已知限制同 {@see canonicalDomain()}
     * 文档）；非 `null` 时委托给 {@see mobileDomainForSite()}（18W-3 已
     * 交付、按 `site_id` 精确匹配的既有实现），不重复一份判断逻辑。
     */
    public function mobileDomain(?int $siteId = null): ?string
    {
        if ($siteId !== null) {
            return $this->mobileDomainForSite($siteId);
        }

        foreach ($this->loadWhitelist() as $domain => $row) {
            if ($row['bind_type'] === 'mobile') {
                return $domain;
            }
        }

        return null;
    }

    /**
     * 指定 `site_id` 绑定的 WAP 域名（阶段 18W「多站（站群）能力」计划
     * 任务包 18W-3，设计文档第 4 节 PC/WAP 切换）：`bind_type=mobile` 且
     * `bind_id` 精确等于 `$siteId`（`$siteId=null` 时匹配默认站点的
     * `bind_id IS NULL` 别名行）的第一条命中。
     *
     * 与 {@see mobileDomain()} 的区别：`mobileDomain()` 不按 `site_id`
     * 过滤，取白名单里第一条 `bind_type=mobile` 的行——多站场景下这可能
     * 是别的具体站点绑定的 WAP 域名，不是调用方想要的那一个；本方法是
     * 18W-3 新增的、site_id 精确匹配的版本，供 `SitePresentationResolver`
     * 判断"当前站点是否绑定了独立 WAP 域名"用。`mobileDomain()`/
     * `canonicalDomain()` 增加可选 `site_id` 参数是 18W-5 的既定后续工作
     * （设计文档第 8 节），本方法不是它们的替代，只服务 PC/WAP 切换这一处。
     */
    public function mobileDomainForSite(?int $siteId): ?string
    {
        foreach ($this->loadWhitelist() as $domain => $row) {
            if ($row['bind_type'] === 'mobile' && $row['bind_id'] === $siteId) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * 全部启用状态的白名单域名行（阶段 14C sitemap/robots 按域独立生成
     * 用）。与 `resolve()`/`canonicalDomain()`/`mobileDomain()` 共用同一份
     * 缓存的白名单，不重新查库、不新增缓存 key。
     *
     * @return array<string, array{domain: string, bind_type: string, bind_id: ?int}>
     */
    public function allBoundDomains(): array
    {
        return $this->loadWhitelist();
    }

    /**
     * `canonicalDomain()` 对应的可信协议（独立审核第二轮 P1 返工）。
     *
     * **第一轮的问题**：`domain` 表不存储协议（14A 交付物，本包不新增
     * 列），第一轮把"协议解析不出合法值时回落 `https`"套用到了
     * `canonicalDomain()` 上——但 `canonicalDomain()` 和 `site.url` 是
     * **两个独立数据源**：前者优先读 `domain` 表 `bind_type=site` 的行，
     * 后者是 `ConfigService` `site` scope 的 `url` 键。站长完全可能只在
     * `domain` 表登记了主域、`site.url` 从未配置或配的是另一个域名——
     * 这种情况下"回落 `https`"不是"缺省用最安全的值"，而是**对一个
     * 完全没有依据的协议凭空下注**：独立审核实测 `site.url=''` +
     * `domain` 表登记 `registered-site.example`（`bind_type=site`）时，
     * 旧版会返回 `canonical: "https://registered-site.example/"`——域名
     * 来自 `domain` 表，协议却是凭空猜的，如果这个域名实际只跑纯 HTTP，
     * 这与第一轮要修的"canonical 指错协议"是同一个 bug，只是换了一条
     * 触发路径。
     *
     * **本轮修法：拿不准协议时不生成，不猜**——只有当 `site.url` 解析出
     * 的 host（归一化后）与 `canonicalDomain()` **一致**时，才认为
     * `site.url` 的协议确实是在描述这同一个域名，返回该协议；否则
     * （`site.url` 未配置、或其 host 与 `canonicalDomain()` 不一致）
     * 返回 `null`，调用方据此不输出 canonical 字段 / 不生成该域名的
     * sitemap，而不是替它凭空猜一个协议——canonical 指错比没有 canonical
     * 更糟（指错会让搜索引擎按错误 URL 合并、详情页不被收录；没有
     * canonical 只是回到"搜索引擎自行判断"的默认行为）。
     *
     * 注意：`canonicalDomain()` 在 `domain` 表没有 `bind_type=site` 登记
     * 行时会回落到 {@see mainDomain()}（同样解析自 `site.url`），这种
     * 情况下本方法与 `mainDomain()` 比较的两边其实是同一个值，天然一致、
     * 天然可信——这也是这条判断没有破坏"未在 `domain` 表登记主域、只配了
     * `site.url`"这个既有正常场景的原因。
     *
     * 只覆盖"站点主域（`canonicalDomain()`）"这一种场景。`mobile`/
     * `type`/`topic` 绑定域名不适用本方法——见 {@see bestEffortScheme()}。
     */
    public function canonicalScheme(): ?string
    {
        $scheme = $this->siteUrlScheme();
        if ($scheme === null) {
            return null;
        }

        $siteHost = $this->mainDomain();
        if ($siteHost === null || $this->canonicalDomain() !== $siteHost) {
            return null;
        }

        return $scheme;
    }

    /**
     * `mobile`/`type`/`topic` 绑定域名的"尽力而为"协议（独立审核第二轮
     * P1 返工新增，取代原先被 `canonicalScheme()` 一并覆盖的那部分职责）。
     *
     * 这些域名与 `canonicalScheme()` 处理的"站点主域"不是同一种情形：
     * `domain` 表从设计上就没有给它们各自存协议列，也没有第二个独立信息
     * 源可供交叉核对——不存在"两处配置互相矛盾，因此不可信"这个信号。
     * 找不到更精确的依据时，套用站点唯一已知的协议配置（`site.url`）仍是
     * 当前唯一可行的默认值，解析不出合法协议时回落 `https`（与本类既有的
     * "配置缺失时按最安全的默认值处理"口径一致）。这不是臆造的区别对待：
     * `canonicalScheme()` 返回 `null` 的前提是"有两个信息源，且它们互相
     * 矛盾"，而这里从头到尾只有一个信息源。
     */
    public function bestEffortScheme(): string
    {
        return $this->siteUrlScheme() ?? 'https';
    }

    /**
     * `site.url` 自身声明的协议，解析不出合法 `http`/`https` 时返回
     * `null`（不在这里回落默认值——是否回落、回落成什么，由调用方
     * `canonicalScheme()`/`bestEffortScheme()` 各自决定）。
     */
    private function siteUrlScheme(): ?string
    {
        $url       = (string) ($this->configService->get('site')['url'] ?? '');
        $schemeRaw = parse_url($url, PHP_URL_SCHEME);
        $scheme    = is_string($schemeRaw) ? strtolower($schemeRaw) : '';

        return in_array($scheme, ['http', 'https'], true) ? $scheme : null;
    }

    /**
     * @return array<string, array{domain: string, bind_type: string, bind_id: ?int}>
     */
    private function loadWhitelist(): array
    {
        // `$key` 的计算本身也是一次 Valkey 读（`CacheKey::make()` 内部靠
        // `currentVersion()` 读整域版本号），必须跟下面的 `get()` 一起包在
        // 同一个 try 里——同 `ConfigService::get()` 踩过的同一个坑，两处
        // 都在阶段 18H 收口，见该类文档「Valkey 降级语义」一节。
        $key = null;

        try {
            $key = $this->cacheKey->make('domain_resolve', '_', 'whitelist');

            $cached = Cache::store('redis')->get($key);
            if ($cached !== null) {
                /** @var array<string, array<string, mixed>> $cached */
                $safe = [];
                foreach ($cached as $domain => $row) {
                    $safe[$domain] = $row + self::WHITELIST_ROW_SAFE_DEFAULTS + ['domain' => $domain];
                }

                /** @var array<string, array{domain: string, bind_type: string, bind_id: ?int}> $safe */
                return $safe;
            }
        } catch (Throwable $e) {
            Log::warning('DomainResolver::loadWhitelist() 读取 Valkey 缓存失败，降级为直接查库：' . $e->getMessage());
        }

        try {
            $rows = Db::name('domain')->where('status', 1)->select()->toArray();
        } catch (Throwable $e) {
            Log::error('DomainResolver::loadWhitelist() 查库也失败，本次请求按未登记任何域名处理（退回主域）：' . $e->getMessage());

            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $map[$row['domain']] = [
                'domain'    => (string) $row['domain'],
                'bind_type' => (string) $row['bind_type'],
                'bind_id'   => $row['bind_id'] !== null ? (int) $row['bind_id'] : null,
            ];
        }

        if ($key !== null) {
            try {
                Cache::store('redis')->set($key, $map, self::CACHE_TTL);
            } catch (Throwable $e) {
                Log::warning('DomainResolver::loadWhitelist() 写回 Valkey 缓存失败，不影响本次返回结果：' . $e->getMessage());
            }
        }

        return $map;
    }

    /**
     * 拼绝对地址用的 authority：`$domain` 是匹配用的归一化域名（不带端口）。它等于 `site.url` 的主域、且 `site.url`
     * 带了非默认端口（http 不是 80、https 不是 443）时补上端口，否则原样返回。
     *
     * 只给**输出**用（301 目标、RSS、sitemap、canonical、推送 URL）；白名单匹配、缓存键、对象存储键仍用归一化域名。
     * 站群域名（`domain` 表绑定的具体站点）表里不存端口，不支持非标准端口（已知限制）。
     */
    public function authorityFor(string $domain): string
    {
        $url  = (string) ($this->configService->get('site')['url'] ?? '');
        $port = parse_url($url, PHP_URL_PORT);
        if (!is_int($port) || $domain === '' || $domain !== $this->mainDomain()) {
            return $domain;
        }
        $default = $this->siteUrlScheme() === 'https' ? 443 : 80;

        return $port === $default ? $domain : $domain . ':' . $port;
    }

    /** {@see canonicalDomain()} 加上 {@see authorityFor()} 的端口。 */
    public function canonicalAuthority(?int $siteId = null): ?string
    {
        $domain = $this->canonicalDomain($siteId);

        return $domain === null ? null : $this->authorityFor($domain);
    }

    /**
     * 主域：`ConfigService` `site` scope 的 `url` 键（站点主 URL）解析出
     * host，再过一遍 `DomainNormalizer`。`site.url` 未配置或无法解析出
     * 合法 host 时返回 `null`（已知限制，见类文档；正常运营站点必须配置
     * `site.url`，这是既有约定，不属于本包新增约束）。
     */
    private function mainDomain(): ?string
    {
        $url = (string) ($this->configService->get('site')['url'] ?? '');
        if ($url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return DomainNormalizer::normalize($host);
    }
}
