<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 「整体结构化数组缓存」域显式注册表（阶段 19K「定时任务页面缓存预热接入
 * + 整体缓存形状失效」计划）。
 *
 * ## 背景
 *
 * 阶段 19A 发布后 `ConfigService` 的 `security` scope 新增 `csp_mode` 字段，
 * 但发布不触发缓存失效，线上继续命中发布前缓存下来的旧形状值（没有
 * `csp_mode` 这个键），`SecurityHeaders` 中间件下标访问触发
 * `Undefined array key`，前台全部 500 约 7 分钟（详见
 * ）。19A-2 给
 * `ConfigService` 单独修了两道防线（缓存 key 带定义指纹 + 命中后按当前
 * 定义兜底合并）。
 *
 * 本仓库还有一批**同形态**的缓存——把一个结构化数组（`array<string,
 * mixed>` 详情/列表记录、`array<string, array<...>>` 映射表等）整体存进
 * Valkey，将来给记录新增展示字段时，同样可能在发布窗口内读到缺新键的
 * 旧缓存。给每一处都照抄 19A-2 那套「定义指纹 + 兜底合并」的重量级修法
 * 不划算——那两道防线是为 `ConfigService`「键集合由代码里的 `SCOPES`
 * 常量动态声明、且每个请求都要读」这个特殊场景设计的；本表覆盖的场景
 * 通常是"字段清单相对固定、发布频率不高"，用一个低改动的统一手段收口
 * 更合适：**发布时执行 `php think cache:cache-bump-shapes`（{@see
 * \app\common\command\CacheBumpShapes}），对本表登记的每个域调用一次
 * `CacheKey::bumpDomain()`**，强制下一次请求全部改读数据库并重新写入
 * 新形状的缓存——写法照抄已有的 `php think config:cache-bump`
 * （{@see \app\common\command\ConfigCacheBump}），只是从"单个 `config`
 * 域"扩展成"一张登记表批量执行"。
 *
 * `README.md`「发布脚本执行迁移后应额外调用」一节已经把
 * `config:cache-bump` 列为发布收尾步骤，本次一并把 `cache:bump-shapes`
 * 加进去（同一小节，见该文件本次改动）。
 *
 * ## 为什么 `config` 域不登记在这里
 *
 * `ConfigService`/`OptionsService` 共用的 `config` 域已经有自己更强的
 * 「定义指纹」防线（缓存 key 本身带着当前字段定义的哈希，定义一变旧 key
 * 天然不会被命中，不依赖任何人记得在发布时手动 bump），比本表这种「必须
 * 有人记得在发布脚本里调用一次命令」的机制更可靠。重复登记只会造成
 * "两套机制到底谁说了算"的误解，因此本表刻意不收 `config`——
 * `tests/Unit/Cache/CacheShapeDomainRegistryScanTest.php` 的正向扫描把它
 * 列进显式豁免名单，并注明理由，不是遗漏。
 *
 * ## 登记的 18 个域
 *
 * 与全仓 `$this->cacheKey->make(...)`/`$this->cacheKey?->make(...)` 调用点
 * 逐一核对过（`tests/Unit/Cache/CacheShapeDomainRegistryScanTest.php`
 * 正向防线：每一处字面量域名都必须在本表登记；反向防线：本表登记的域
 * 都能在全仓找到至少一处调用点）：
 *
 * | 域 | 缓存内容 | 消费方 |
 * |---|---|---|
 * | `vod` | 影片列表/详情 | `VodPublicService` |
 * | `art` | 文章列表/详情 | `ArtPublicService` |
 * | `manga` | 漫画列表/详情 | `MangaPublicService` |
 * | `actor` | 演员列表/详情 | `ActorPublicService` |
 * | `role` | 角色列表/详情 | `RolePublicService` |
 * | `topic` | 专题列表/详情 | `TopicPublicService` |
 * | `website` | 网址导航列表/详情 | `WebsitePublicService` |
 * | `live` | 直播列表/详情 | `LivePublicService` |
 * | `live_category` | 直播分类列表 | `LiveCategoryPublicService` |
 * | `type` | 公开分类树/分类页 | `TypeService::publicTree()`/`webPage()` |
 * | `domain_resolve` | 多域名白名单 | `DomainResolver::loadWhitelist()` |
 * | `site_resolve` | 站点模板目录与状态整表 | `SiteResolver::loadCatalog()` |
 * | `user_group` | 会员组定义（`type_rules`/`popedom`） | `UserAccessService::groupDefinitions()` |
 * | `vod_audit_rule` | 启用的审核规则 | `VodAuditRuleService::enabledRules()`（该类另有自己的 `isFreshShape()` 兜底，见其类文档，两道防线并存不冲突） |
 * | `link` | 友情链接公开列表 | `LinkService::publicList()` |
 * | `player` | 播放器 JS 源码+ETag | `PlayerService::jsFor()` |
 * | `search` | 搜索结果/联想词 | `SearchService::search()`/`suggest()` |
 * | `theme_display` | 主题呈现层配置（v10 mctheme.php 对应，单例整行） | `ThemeDisplayConfigService::get()` |
 * | `template_pack` | 动态模板包目录索引（dir => 当前 version 整表） | `DynamicTemplatePackRegistry::loadIndex()` |
 * | `legacy_provide` | 旧入口 `api.php/provide/*` 整页输出 | `LegacyProvideService::handle()` |
 *
 * `ContentVoteService::assertVisible()`/`app\common\service\provide\
 * ProvideService::query()` 的 `$this->cacheKey->make($contentType, ...)`/
 * `make($type, ...)` 用的是运行时变量而非字面量，但取值范围
 * （`vod`/`art`/`manga`）已经是上面登记的域，不是新增域，扫描测试把这
 * 两处列进"允许动态域名"的白名单（同 `QueueRegistryScanTest` 的既有
 * 处置方式），不是遗漏。
 *
 * `OptionsService::get()` 缓存的是 `array<int, string>`（纯列表，元素是
 * 字符串，没有具名字段），不存在"新增字段导致旧缓存缺键"这个问题形态
 * ——它的缓存键已经带上了具体选项名（`options:<key>`），新增一个选项
 * 只是新增一个从未写过的 key，天然缓存未命中，不属于本表要收口的风险。
 * `OptionsService` 与 `ConfigService` 共用同一个 `config` 域，写操作也是
 * `bumpDomain('config')`，因此即使某天真的需要失效也已经搭在 `config`
 * 域的既有机制上，不需要单独登记。
 *
 * ## `template_pack` 域（阶段 19「模板/主题管理」计划任务包 TPL-1 独立
 * 审核返工 R1，2026-09-25）
 *
 * 与其它 17 个域不同，`template_pack` 不是"发布后按需 `cache:bump-shapes`
 * 兜底"，而是**前台渲染路径唯一被允许触达的入口**：整改前
 * `ThemeRenderer`/`TemplateListService::list()`/`materialize()` 每个前台
 * 请求都各自直接查一次对象存储（`listContents`/`fileExists`/`read
 * current.json`），对象存储挂起（`docker pause`）时每个页面都被拖住
 * （实测数据见 
 * 「实现记录」订正 5）。`DynamicTemplatePackRegistry::loadIndex()` 把
 * "对象存储里当前有哪些动态模板包、各自当前版本号是多少"整表缓存进本域，
 * 发布/保存/删除/回滚/提升（`TemplatePackageService::writeVersion()`
 * 唯一写口）后 `bumpDomain('template_pack')`；渲染路径只读这份索引，
 * 索引未命中时才回源对象存储重建，重建失败（对象存储不可达）时**不**
 * 把失败结果写回缓存——否则一次抖动会让全部动态包在 TTL 窗口内被误判
 * 成"不存在"，直接影响前台可用性。
 */
final class CacheShapeDomainRegistry
{
    /**
     * @var array<string, string>
     */
    private const ENTRIES = [
        'vod'             => 'VodPublicService 影片列表/详情',
        'art'             => 'ArtPublicService 文章列表/详情',
        'manga'           => 'MangaPublicService 漫画列表/详情',
        'actor'           => 'ActorPublicService 演员列表/详情',
        'role'            => 'RolePublicService 角色列表/详情',
        'topic'           => 'TopicPublicService 专题列表/详情',
        'website'         => 'WebsitePublicService 网址导航列表/详情',
        'live'            => 'LivePublicService 直播列表/详情',
        'live_category'   => 'LiveCategoryPublicService 直播分类列表',
        'type'            => 'TypeService 公开分类树/分类页',
        'domain_resolve'  => 'DomainResolver 多域名白名单',
        'site_resolve'    => 'SiteResolver 站点模板目录与状态整表',
        'user_group'      => 'UserAccessService 会员组定义',
        'vod_audit_rule'  => 'VodAuditRuleService 启用的审核规则',
        'link'            => 'LinkService 友情链接公开列表',
        'player'          => 'PlayerService 播放器 JS 源码',
        'search'          => 'SearchService 搜索结果/联想词',
        'search_hot'      => 'SearchService::hotWords() 热搜词聚合',
        'legacy-search'   => 'LegacySearchApiService 旧入口搜索与联想',
        'theme_display'   => 'ThemeDisplayConfigService 主题呈现层配置（单例整行）',
        'template_pack'   => 'DynamicTemplatePackRegistry 动态模板包目录索引（dir => 当前 version 整表）',
        'plugin_market'   => 'SignedCatalogFetcher 已验签的插件市场目录与备份',
        'template_market' => 'SignedCatalogFetcher 已验签的模板市场目录与备份',
        'legacy_provide'  => 'LegacyProvideService 旧入口 api.php/provide 整页输出',
        'analytics'       => 'AnalyticsReportService 运营报表整份结果',
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $domain): bool
    {
        return array_key_exists($domain, self::ENTRIES);
    }

    /**
     * @return array<int, string>
     */
    public static function domains(): array
    {
        return array_keys(self::ENTRIES);
    }

    public static function describe(string $domain): string
    {
        return self::ENTRIES[$domain] ?? throw new \InvalidArgumentException("未登记的缓存形状域：{$domain}");
    }
}
