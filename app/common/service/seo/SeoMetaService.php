<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\SiteResolver;
use app\common\service\UrlRuleService;
use app\common\util\InstallDir;
use app\common\util\SeoTemplateRenderer;
use think\facade\Db;

/**
 * `GET /api/seo/meta`（阶段 14「SEO、静态化、多域名」计划任务包 14C）：
 * 按前端传入的当前页面路径，返回 title/description/keywords/canonical/
 * alternate/og 字段。
 *
 * **取舍 3（`Host` 不可信）在本类的落地方式是"结构性地不读它"**：
 * `canonical()`/`alternate()` 用到的域名只来自 `DomainResolver::
 * canonicalDomain()`/`mobileDomain()`——两者都只读 `domain` 表白名单与
 * `ConfigService` 的 `site.url`，本类自始至终不接触
 * `$request->domainContext`、不接触请求 `Host`，因此伪造 `Host` 头
 * 无论内容是什么都不可能出现在返回值里，这比"读到之后再校验"更强，是
 * 从代码路径上直接切断了这个输入源。
 *
 * **`$siteId` 参数（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站
 * SEO 集成、预热与推送按站点扇出」新增）不破坏这条取舍**：`meta()` 的
 * 调用方（`app\api\controller\Seo`）传入的是
 * `$request->domainContext['site_id']`——一个已经过 `DomainResolver::
 * resolve()` 白名单校验、只可能是 `null` 或某个真实 `site.id` 的
 * **派生整数**，不是原始 `Host` 字符串本身；本类拿到这个整数后只用来
 * 查 `SiteResolver::find()`，同样不直接接触请求对象或原始 Host，与
 * `canonicalDomain($siteId)`/`mobileDomain($siteId)` 属于同一类"结构性
 * 可信"输入，取舍 3 防的是"直接采信未经校验的原始 Host"，不是"禁止
 * 使用任何派生自域名解析结果的值"。
 *
 * **URL 协议（独立审核第一、二轮 P1 返工）**：第一轮把硬编码的
 * `https://` 改成读 `site.url` 配置的协议，但第二轮审核指出
 * `canonicalDomain()`（`domain` 表 `bind_type=site` 行）与 `site.url`
 * 是两个独立数据源，二者可能互相矛盾（`site.url` 未配置、或指向另一个
 * 域名）——这种矛盾下"协议解析不出时回落 `https`"仍是在凭空下注。本轮
 * 改为：`canonical` 用 `DomainResolver::canonicalScheme()`（**可能是
 * `null`**——只有 `site.url` 的 host 与 `canonicalDomain()` 一致时才
 * 认为协议可信，不一致或 `site.url` 未配置时不生成 canonical，见该方法
 * 类文档），`alternate`（移动端域名）用 `DomainResolver::
 * bestEffortScheme()`（`mobile`/`type`/`topic` 域名没有第二个信息源可
 * 交叉核对，套用 `site.url` 协议仍是唯一可行的默认值，解析不出时回落
 * `https`）。canonical 指错协议比没有 canonical 更糟：指错会让搜索引擎
 * 按错误 URL 合并、内容不被收录，没有 canonical 只是回到默认行为。
 *
 * **取舍 7（移动端独立域名共享数据）**：`canonical` 恒指向
 * `canonicalDomain()`（`bind_type=site` 的域，或其回落值），不随当前
 * 访问域名变化；`mobileDomain()` 非空时追加一条 `alternate`，标注
 * `media` 供 `<link rel="alternate">` 使用——内容数据（title/description/
 * keywords 的渲染结果）与访问域名无关，同一路径无论走主域还是移动端域
 * 访问，返回的内容字段完全一致，只有 `canonical`/`alternate` 这两个
 * URL 字段体现域名差异。
 *
 * **占位符渲染（取舍 6）**：模板本身的白名单校验在保存时已经做过
 * （`ConfigService::isValidSeoTemplate()`），本类只管把已校验合法的模板
 * 交给 `SeoTemplateRenderer::render()`（纯 `strtr()`，不解释执行任何
 * 内容）。
 *
 * **页型分桶（独立审核第一、二轮 P1 返工，替换初版的"只覆盖 home/type/vod
 * 三种页型"）**：第一轮把 art/manga/actor/role/topic/website/live 七种
 * 内容类型统一退化成 home 模板判定不算交付；第二轮审核又指出第一轮"对齐
 * v10 三桶结构"的归因是错的——v10 真实结构不是三个通用桶，下面是准确版本
 * （出处均为 v10 核心/后台文件，非任何主题/插件私有扩展）：
 *
 * 1. v10 `application/extra/maccms.php:607-636` 的 `config['seo']`
 *    默认值是 `vod`/`art`/`actor`/`role`/`plot` **五组互相独立、值也不同**
 *    的 `name`(标题)/`key`(关键字)/`des`(描述) 三字段（如 vod 组默认关键字
 *    是"短视频,搞笑视频…"，art 组是"新闻资讯,娱乐新闻…"）；后台
 *    `application/admin/controller/System.php::configseo()` 配合
 *    `application/admin/view_new/system/configseo.html` 的**六个独立
 *    Tab**（多算一个 `website`）与语言包
 *    `application/lang/zh-cn.php:1761-1771` 的
 *    `admin/system/configseo/vod_index`……`website_index` 六项一起印证：
 *    这是"每个内容类型的频道首页各自一份配置，字段**形状**相同、字段
 *    **值**互相独立"，不是"多个页面共用同一组字段值"。
 * 2. v10 核心 `application/common/controller/All.php::
 *    mergeDetailSeoIntoMaccms()`（第 346-397 行）覆盖 vod(mid=1)/
 *    manga(mid=8)/art(其余) 三种详情页，但**这根本不是一套可配置模板**：
 *    优先用 AI 生成结果（`seo_ai_result` 表，见
 *    `application/common/model/SeoAiResult.php` 的 `seo_title`/
 *    `seo_keywords`/`seo_description` 三列），没有 AI 结果时才退回硬编码
 *    拼接（`标题 = 实体名称 + " - " + 站点名`、`关键字 = 实体标签 + 实体
 *    分类`、`描述 = 实体简介，为空则截断正文`），且整套逻辑挂在
 *    `config['ai_seo']['template_inject']` 开关后面，默认未必开启。
 *
 * 结论：v10 既没有"三个通用桶"，详情页也没有站长可配置的模板。本类的
 * `home`/`type`/`detail` 三桶 + 白名单占位符模板是**参考 v10"单实体详情页
 * 共用同一套合成规则、各自查询自身字段拼值"这个思路后的有意再设计**，
 * 不是对齐 v10 已有结构——比 v10 硬编码默认拼接更灵活、且不依赖 AI 结果表
 * （已验证 `strtr()` 无注入面），代价是不再支持 v10 那五组"频道首页各自
 * 独立配置"的能力：这类"内容类型全部内容首页"（如 `vod/index`）路由 v11
 * 本身不存在（`app/web/route/route.php` 只有站点首页/`type/:en`具体分类
 * 页/8 种详情页三类前台路由），已记入
 *  "范围外"一节，
 * 不属于本类遗漏适配。
 *
 * 三桶的实际形状（字段数不变，仍是 9 个模板字段 + 2 个 sitemap 上限字段
 * = 11，不随内容类型数量膨胀）：
 * - `home`：站点首页专属。
 * - `type`：列表/分类页（当前只有 `type/:en` 命中；未来其它列表型路由
 *   可以直接复用这一桶，不需要新增字段）。
 * - `detail`：单实体详情页，覆盖 `vod`/`art`/`manga`/`actor`/`role`/
 *   `topic`/`website`/`live` 共 8 种内容类型，每种类型各自查询自己的
 *   实体表拿 `name`/`type_name`（`live` 用 `live_category`）/`year`
 *   （仅 `vod` 有效，其余类型留空，模板里没配 `{year}` 占位符时不受
 *   影响）填充同一套模板占位符。
 *
 * `search` 等无单一实体、无列表可归类的路径仍统一落 `home` 桶。
 */
final class SeoMetaService
{
    /** ：install_dir（拼对外绝对地址时加在路径前；读一次缓存）。 */
    private ?string $installDir = null;

    /**
     * `parseRoute()` 识别出的 8 种详情页内容类型 => 对应 DB 表名。
     */
    private const DETAIL_TABLES = [
        'vod'     => 'vod',
        'art'     => 'art',
        'manga'   => 'manga',
        'actor'   => 'actor',
        'role'    => 'role',
        'topic'   => 'topic',
        'website' => 'website',
        'live'    => 'live',
    ];

    /**
     * 详情页内容类型中，实体表带 `type_id` 列、可查 `type.name` 作为
     * `{type_name}` 的子集（`role`/`topic` 没有 `type_id`，`live` 走
     * `live_category`，见下方 `loadDetailValues()`）。
     */
    private const DETAIL_TYPE_ID_KINDS = ['vod', 'art', 'manga', 'actor', 'website'];

    /**
     * 详情页内容类型中，实体表带 `recycled_at` 列的子集（`live` 没有这一
     * 列，见 `LivePublicService` 类文档）。
     */
    private const DETAIL_RECYCLABLE_KINDS = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /**
     * `$siteId`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
     * 集成、预热与推送按站点扇出」新增）：来自
     * `$request->domainContext['site_id']`（`DomainResolve` 中间件解析
     * 出的、经白名单校验的结果，不是原始 `Host`，读取它不违反类文档
     * 「取舍 3」——那条取舍防的是"直接采信请求 `Host`"，`site_id` 是
     * `DomainResolver::resolve()` 内部命中 `domain` 表白名单后才算出的
     * 派生值，与 `canonical`/`alternate` 一直以来读取
     * `DomainResolver::canonicalDomain()`/`mobileDomain()` 属于同一类
     * "结构性可信"的输入）。`null`（默认站点，或未挂 `DomainResolve` 的
     * 调用路径）时行为与本参数新增前逐字节一致。
     *
     * @return array<string, mixed>
     */
    public function meta(string $path, ?int $siteId = null): array
    {
        $route = $this->parseRoute($path);

        $site     = $siteId !== null ? $this->siteResolver->find($siteId) : null;
        $siteName = $site   !== null ? $site['name'] : (string) $this->configService->get('site')['name'];
        $seo      = $this->configService->get('seo');

        $values = [
            'site_name'   => $siteName,
            'keywords'    => $site !== null ? $site['keywords'] : (string) $this->configService->get('site')['keywords'],
            'description' => $site !== null ? $site['description'] : (string) $this->configService->get('site')['description'],
            'name'        => '',
            'type_name'   => '',
            'year'        => '',
        ];

        $pageType = 'home';

        if ($route['type'] === 'type') {
            $pageType = 'type';
            $typeRow  = Db::name('type')->where('en', $route['en'])->where('status', 1)->find();
            if ($typeRow !== null) {
                $values['type_name'] = (string) $typeRow['name'];
            }
        } elseif ($route['type'] === 'detail') {
            $pageType = 'detail';
            $values   = array_merge($values, $this->loadDetailValues((string) $route['kind'], (int) $route['id']));
        }

        $title       = SeoTemplateRenderer::render((string) $seo["title_template_{$pageType}"], $values);
        $description = SeoTemplateRenderer::render((string) $seo["description_template_{$pageType}"], $values);
        $keywords    = SeoTemplateRenderer::render((string) $seo["keywords_template_{$pageType}"], $values);

        $canonicalPath = $this->canonicalPath($route, $path);

        $canonicalDomain = $this->domainResolver->canonicalDomain($siteId);
        $canonical       = ($canonicalDomain !== null && $canonicalPath !== null)
            ? $this->canonicalUrl($canonicalDomain, $canonicalPath, $siteId)
            : null;

        $alternate    = [];
        $mobileDomain = $this->domainResolver->mobileDomain($siteId);
        if ($mobileDomain !== null && $canonicalPath !== null) {
            $alternate[] = [
                'domain' => $mobileDomain,
                'href'   => $this->alternateUrl($mobileDomain, $canonicalPath),
                'media'  => 'only screen and (max-width: 640px)',
            ];
        }

        $hreflang = $this->buildHreflang((string) $route['type'], $canonical, $canonicalDomain, $canonicalPath, $siteId);

        return [
            'title'       => $title,
            'description' => $description,
            'keywords'    => $keywords,
            'canonical'   => $canonical,
            'alternate'   => $alternate,
            'hreflang'    => $hreflang,
            'og'          => [
                'title'       => $title,
                'description' => $description,
                'type'        => 'website',
                'url'         => $canonical,
            ],
        ];
    }

    /**
     * 查询单个详情页内容类型的实体数据，构造 `{name}`/`{type_name}`/
     * `{year}` 占位符值。实体不存在（已删/未命中）时返回全空值，与找不到
     * 分类/影片时的既有降级口径一致（不抛异常，模板照常渲染，只是这几个
     * 占位符是空字符串）。
     *
     * @return array{name: string, type_name: string, year: string}
     */
    private function loadDetailValues(string $kind, int $id): array
    {
        $values = ['name' => '', 'type_name' => '', 'year' => ''];

        $table = self::DETAIL_TABLES[$kind] ?? null;
        if ($table === null) {
            return $values;
        }

        $query = Db::name($table)->where('id', $id);
        if (in_array($kind, self::DETAIL_RECYCLABLE_KINDS, true)) {
            $query = $query->whereNull('recycled_at');
        }
        $row = $query->find();

        if ($row === null) {
            return $values;
        }

        $values['name'] = (string) $row['name'];

        if ($kind === 'vod') {
            $year           = (int) $row['year'];
            $values['year'] = $year > 0 ? (string) $year : '';
        }

        if (in_array($kind, self::DETAIL_TYPE_ID_KINDS, true)) {
            $typeName = Db::name('type')->where('id', (int) $row['type_id'])->value('name');
            if ($typeName !== null) {
                $values['type_name'] = (string) $typeName;
            }
        } elseif ($kind === 'live') {
            $typeName = Db::name('live_category')->where('id', (int) $row['cate_id'])->value('name');
            if ($typeName !== null) {
                $values['type_name'] = (string) $typeName;
            }
        }

        return $values;
    }

    /**
     * `url_rule` 页型 => `parseRoute()` 详情桶的内容类型（阶段 19「伪静态
     * 路由引擎」设计批次四）。`play`/`down` 的主体内容是"某条视频"，
     * `manga_chapter` 是"某部漫画"——与 `UrlRuleService::buildFromResolved()`/
     * `resolveAlias()` 「复用 vod_id_mode/manga_id_mode」同一先例，SEO
     * 元数据同样按其所属内容渲染（标题/简介本来就该是那条视频/那部漫画
     * 的，不需要为播放页/下载页/章节页单独定义一套模板字段）。
     *
     * @var array<string, string>
     */
    private const URL_RULE_DETAIL_KIND = [
        'vod'  => 'vod', 'art' => 'art', 'manga' => 'manga', 'actor' => 'actor',
        'role' => 'role', 'topic' => 'topic', 'website' => 'website', 'live' => 'live',
        'play' => 'vod', 'down' => 'vod', 'manga_chapter' => 'manga',
    ];

    /**
     * 路由识别：先按 `app/web/route/route.php` 现有 24 条显式路由的原生
     * 形状（`type/:en` 与 `{vod,art,manga,actor,role,topic,website,live}/:id`，
     * 含可选语言前缀）识别——这一段逻辑保持原样不改，保证默认 `url_rule`
     * 配置下 `GET /api/seo/meta?path=/vod/123` 这类既有请求的返回值逐字节
     * 不变（`url_rule.vod` 出厂默认模板带 `.html` 后缀，与原生形状本就不
     * 同，不会在这一段提前拦截）。
     *
     * **阶段 19「伪静态路由引擎」设计批次四新增**：原生形状未命中时，改用
     * `UrlRuleService::parseAny()` 按当前 `url_rule` 配置再尝试一次——
     * 这正是 `docs/contracts/theme-seo.md`「已知限制/未来待办」一节早就
     * 预告的那处必须同步的升级点：`url_rule` 一旦真正接入路由（阶段 19
     * 批次三 `UrlRuleDispatch` 已接入），`parseRoute()` 不跟着识别 `.html`
     * 后缀这类自定义形状，会让所有走这类地址访问的页面的 SEO 元数据集体
     * 退化成首页模板。两段判断都不命中才落 `other`（按 home 页型渲染）。
     *
     * @return array{type: string, kind: ?string, en: ?string, id: ?int}
     */
    private function parseRoute(string $path): array
    {
        $trimmed = trim($path, '/');

        if ($trimmed === '' || (!str_contains($trimmed, '/') && in_array($trimmed, (array) $this->configService->get('lang')['enabled'], true))) {
            return ['type' => 'home', 'kind' => null, 'en' => null, 'id' => null];
        }

        // 剥离可选语言前缀（`:lang/xxx/:id` 形状），语言段本身对页型判断
        // 无影响，直接丢弃。
        $segments = explode('/', $trimmed);
        if (count($segments) === 3 && preg_match('/^[a-zA-Z-]+$/', $segments[0]) === 1) {
            $segments = array_slice($segments, 1);
        }

        if (count($segments) === 2 && $segments[0] === 'type' && preg_match('/^[\w-]+$/', $segments[1]) === 1) {
            return ['type' => 'type', 'kind' => null, 'en' => $segments[1], 'id' => null];
        }

        if (count($segments) === 2 && isset(self::DETAIL_TABLES[$segments[0]]) && preg_match('/^\d+$/', $segments[1]) === 1) {
            return ['type' => 'detail', 'kind' => $segments[0], 'en' => null, 'id' => (int) $segments[1]];
        }

        $matched = $this->urlRuleService->parseAny($path);
        if ($matched !== null) {
            if ($matched['type'] === 'type') {
                return ['type' => 'type', 'kind' => null, 'en' => (string) $matched['params']['en'], 'id' => null];
            }

            $kind = self::URL_RULE_DETAIL_KIND[$matched['type']] ?? null;
            if ($kind !== null && array_key_exists('id', $matched['params'])) {
                return ['type' => 'detail', 'kind' => $kind, 'en' => null, 'id' => (int) $matched['params']['id']];
            }
        }

        return ['type' => 'other', 'kind' => null, 'en' => null, 'id' => null];
    }

    /**
     * canonical/alternate 的**路径**部分（阶段 19「伪静态路由引擎」设计
     * 批次四验收返工，2026-09-25）：不再原样回显调用方传入的 `$path`，
     * 改成按 `parseRoute()` 已经识别出的页型/实体标识，重新用
     * `UrlRuleService::build()`/`buildFromResolved()` 生成**当前**规则下
     * 的规范路径——与 `SitemapBuildService::buildContentPath()`/
     * `SeoPushService::registerBatch()` 生成地址、`UrlRuleDispatch::
     * redirectToCurrentAddress()` 301 目标，读的是**同一份** `url_rule`
     * 配置、走的是同一套 `resolveAlias()`/`buildFromResolved()`，因此四者
     * 对同一条内容给出的地址逐字相等（回归见
     * `tests/Feature/Seo/UrlRuleAddressConsistencyHttpTest.php`）。
     *
     * **返工原因**：初版（本文件早先的实现记录）只把 `parseRoute()` 的
     * 识别能力升级到能读懂 `url_rule` 形状的地址，但 canonical 本身仍然
     * 是"调用方给什么路径就原样拼域名"——这意味着"用 `.html` 形状的地址
     * 访问"与"用原生 `/vod/{id}` 形状访问"会得到两个不同但都"自证有效"的
     * canonical，而 sitemap/推送已经统一只产出 `.html` 形状，等于告诉
     * 搜索引擎"这条内容有两个地址"。审核判定"衔接点本包不做"不成立，本次
     * 一并补上。
     *
     * **三种页型分别处理**：
     * - `home`：固定 `/`（与 `SitemapBuildService::collectUrls()` 的
     *   `bind_type=site` 分支同一处理，不存在"内容标识"可供反解）。
     * - `type`：{@see UrlRuleService::buildFromResolved()}
     *   （`type` 分支，按 `en` 查存在性 + 当前 `type_id_mode` 重新编码）。
     * - `detail`：同一方法（内容类型分支，按 `id` 查存在性 + 当前
     *   `<kind>_id_mode` 重新编码）。`kind` 恒为 `parseRoute()` 已经折叠
     *   过的 8 个基础内容类型之一（`play`/`down`/`manga_chapter`→
     *   `vod`/`vod`/`manga`，见 `URL_RULE_DETAIL_KIND`），因此永远落在
     *   `buildFromResolved()` 不需要 `sid`/`nid` 这类额外占位符的模板上。
     * - `other`（无单一实体、无法归类的路径，如 `/search`）：**维持改动前
     *   的行为**，原样回显 `$path`——这类页面本来就不出现在 sitemap/推送
     *   列表里，不存在"两个地址"的搜索引擎歧义，扩大这条路径的处理范围
     *   超出本次验收返工要解决的问题，如实记为范围外（设计文档「实现
     *   记录」一节）。
     *
     * 返回 `null` 表示"这条内容当前查不到"（`type`/`detail` 分支内容不
     * 存在或已回收）——调用方据此让 `canonical`/`alternate` 都是
     * `null`/`[]`，不生成一个指向不存在内容的地址（与 301 环节"内容不
     * 存在就不生成新地址"同一口径），比"退回原样 `$path`"更诚实。
     *
     * @param array{type: string, kind: ?string, en: ?string, id: ?int} $route
     */
    private function canonicalPath(array $route, string $path): ?string
    {
        return match ($route['type']) {
            'home'   => '/' . trim($path, '/'),
            'type'   => $this->urlRuleService->buildFromResolved('type', ['en' => (string) $route['en']]),
            'detail' => $this->urlRuleService->buildFromResolved((string) $route['kind'], ['id' => (int) $route['id']]),
            default  => $path,
        };
    }

    /**
     * canonical 专用。默认站点（`$siteId === null`）用
     * `DomainResolver::canonicalScheme()`——拿不准协议时返回 `null`，此时
     * 不生成 canonical（见类文档"URL 协议"一节）。**具体站点（阶段 18W-5
     * 新增）改用 `bestEffortScheme()`**：`canonicalScheme()` 的"协议
     * 是否可信"判断依据是"`site.url` 的 host 与 `canonicalDomain()`
     * （默认站点的）一致"——具体站点没有自己独立的 `url`/协议配置可供
     * 交叉核对，`site.url` 与具体站点的域名几乎永远不一致，如果仍然调用
     * `canonicalScheme()`，会让每一个具体站点的 `canonical` 都被误判成
     * "协议不可信"而返回 `null`，这不是"矛盾"，是"根本没有可比较的
     * 第二个信息源"——与 `alternateUrl()`（`mobile`/`type`/`topic` 域名）
     * 处理"没有第二个信息源"场景的既定选择一致。
     */
    private function canonicalUrl(string $domain, string $path, ?int $siteId): ?string
    {
        $scheme = $siteId === null ? $this->domainResolver->canonicalScheme() : $this->domainResolver->bestEffortScheme();

        return $scheme !== null ? $scheme . '://' . $this->domainResolver->authorityFor($domain) . $this->withInstallDir($path) : null;
    }

    /**
     * alternate（移动端域名）专用：没有第二个信息源可交叉核对，套用
     * `DomainResolver::bestEffortScheme()` 的尽力而为默认值。
     */
    private function alternateUrl(string $domain, string $path): string
    {
        return $this->domainResolver->bestEffortScheme() . '://' . $domain . $this->withInstallDir($path);
    }

    /**
     * hreflang（阶段 19「内容多语言」设计批次任务包 19J-4 新增，设计文档
     * §4.5）：对 `lang.enabled` 里的每个语言（含默认语言）各输出一条 URL，
     * 加一条 `x-default` 指向不带前缀的默认语言 URL。
     *
     * **语义与既有 `page.alternates`（`app/web/controller/*.php`，见
     * `docs/contracts/theme-data.md`）不同，故意不对齐**：hreflang 声明的
     * 是"这个 URL 是给这个语言的访客看的"，不是"这个 URL 有原创译文
     * 内容"，两者不等价——本方法不查询任何语言的译文是否存在，`lang.enabled`
     * 里的每个语言（不管有没有真实译文）都必须各出现一条，语言数与
     * hreflang 条数（不含 `x-default`）恒相等。
     *
     * **`lang.enabled` 只有 1 个语言（单语站点）时返回空数组**——
     * 单语站点不存在"给别的语言的访客看的 URL"，声明 hreflang 反而会让
     * 搜索引擎误以为存在其它语言版本。
     *
     * **URL 生成一律走 `UrlRuleService`，不另起拼接逻辑**：本方法复用
     * `meta()` 已经算出的 `$canonicalPath`（`canonicalPath()` 内部调用
     * `UrlRuleService::buildFromResolved()` 生成）与
     * `$canonicalDomain`/协议，只在其基础上按语言加前缀——与
     * `app/web/controller/Vod.php::translatedLangs()` 循环体内
     * "默认语言不加前缀，其它语言加 `/{lang}` 前缀"的既有惯例一致。
     *
     * `$canonicalPath`/`$canonicalDomain`/协议任一为 `null` 时（内容不
     * 存在、协议不可信）返回空数组——与 `canonical` 同一降级口径，不生成
     * 指向不确定地址的 hreflang。
     *
     * `home` 使用固定根路径基准，避免当前首页前缀与备选语言叠加。
     * `other`（如 `/search`）的路径是调用方原样回显、可能已经带了语言
     * 前缀，无法可靠地再加前缀，故返回空数组。
     *
     * @return list<array{lang: string, href: string}>
     */
    private function buildHreflang(string $pageType, ?string $canonical, ?string $canonicalDomain, ?string $canonicalPath, ?int $siteId): array
    {
        if ($pageType !== 'home' && $pageType !== 'type' && $pageType !== 'detail') {
            return [];
        }

        if ($canonical === null || $canonicalDomain === null || $canonicalPath === null) {
            return [];
        }

        $lang         = $this->configService->get('lang');
        $enabledLangs = (array) $lang['enabled'];
        $defaultLang  = (string) $lang['default'];

        if (count($enabledLangs) <= 1) {
            return [];
        }

        $scheme = $siteId === null ? $this->domainResolver->canonicalScheme() : $this->domainResolver->bestEffortScheme();
        if ($scheme === null) {
            return [];
        }

        $canonicalPath = $pageType === 'home' ? '/' : $canonicalPath;
        $hreflang      = [];
        foreach ($enabledLangs as $enabledLang) {
            $enabledLang = (string) $enabledLang;
            $path        = $enabledLang === $defaultLang ? $canonicalPath : '/' . $enabledLang . ($pageType === 'home' ? '' : $canonicalPath);
            $hreflang[]  = [
                'lang' => $enabledLang,
                'href' => $scheme . '://' . $canonicalDomain . $this->withInstallDir($path),
            ];
        }

        $defaultHref = $scheme . '://' . $canonicalDomain . $this->withInstallDir($canonicalPath);
        $hreflang[]  = [
            'lang' => 'x-default',
            'href' => $defaultHref,
        ];

        return $hreflang;
    }

    private function withInstallDir(string $path): string
    {
        return InstallDir::prefix($path, $this->installDir ??= InstallDir::current());
    }
}
