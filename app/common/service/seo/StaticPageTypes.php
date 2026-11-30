<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * 静态生成（阶段 18U）覆盖的页型白名单：`app/web` 当前真实存在渲染入口的
 * 页面，逐个对应 `app/web/route/route.php` 的路由（ 第 1.2 节现状核实结论）。
 *
 * **不包含** rss（`app/web`/`app/api` 都没有 RSS 输出，18U 验收方决定
 * 第 2 条：移出本包）、`play`/`down`/`search`（个性化/时效性强，见设计
 * 文档 4.1 节对应行）。
 *
 * **`actor_index`/`role_index`/`topic_index`/`website_index`/`live_index`
 * 五个列表页型（阶段 19「前台内容列表页」计划任务包 19T 新增）**：18U
 * 交付时 `app/web` 没有这五类内容的列表页路由，验收方决定第 1 条裁定
 * "本包不补，另行立项"——19T 交付了对应路由/控制器（`GET /actor` 等），
 * 这里就是那次立项，见 {@see LIST_TYPES} 类文档。
 *
 * `config.static.page_types` 的合法取值集合、`ConfigService::
 * assertStaticConsistent()` 的校验依据、`StaticWarmTaskService`/`WarmJob`
 * 的遍历依据，三处共用本类常量，不各自维护一份清单。
 */
final class StaticPageTypes
{
    public const HOME = 'home';

    public const TYPE = 'type';

    /**
     * 八个内容详情页型，与 `PageCacheInvalidator::contentTag()`/
     * `categoryTag()` 的 `<domain>` 取值集合一致（同一批八个内容域，
     * 历史上就是同一个集合，这里沿用不新造）。
     *
     * **与 `UrlRuleService::TYPES` 的关系（阶段 19 起不再完全相同）**：
     * `UrlRuleService::TYPES` 自阶段 19 伪静态路由引擎设计批次二起扩容为
     * 12 个（这 8 个详情页型 + `type`/`play`/`down`/`manga_chapter`），
     * 是这里 8 个的超集，不再逐字相等——本类只关心"静态生成覆盖的页型"，
     * 与"`url_rule` 规则引擎支持的页型"是两个不同维度的清单，恰好曾经
     * 相等，不代表必须保持相等。
     *
     * @var array<int, string>
     */
    public const DETAIL_TYPES = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live'];

    public const ACTOR_INDEX = 'actor_index';

    public const ROLE_INDEX = 'role_index';

    public const TOPIC_INDEX = 'topic_index';

    public const WEBSITE_INDEX = 'website_index';

    public const LIVE_INDEX = 'live_index';

    /**
     * 演员/角色/专题/网址/直播列表页（阶段 19「前台内容列表页」计划任务包
     * 19T，对齐总表 P1-2；对应 v10 `Make::opt()` 的 `actor_index`/
     * `role_index`/`topic_index` 三个 `ac`，18U 交付时曾裁定「`app/web`
     * 没有对应路由，不补，另行立项」——19T 就是那次立项，见
     * `app\common\service\schedule\action\PageCachePrewarmAction` 类文档
     * 「v10 `ac` 参数 → v11 页型/参数映射表」）。`website_index`/
     * `live_index` 两个是 v11 原生新增（v10 没有对应模块/`ac`，与
     * `DETAIL_TYPES` 里 manga/website/live 三个"v11 原生新增"同一先例，
     * 不算偏离）。
     *
     * 与 `DETAIL_TYPES`/`HOME` 的关键差异：这五个页型跟 `HOME` 一样是
     * "单一页面"，不按主键批量枚举目标（`Actor::index()` 等控制器方法
     * 不接受 `id` 参数），因此同属 {@see SINGLE_TARGET_TYPES}，`type_ids`
     * 对它们不适用，与 `HOME` 同一处置。
     *
     * @var array<int, string>
     */
    public const LIST_TYPES = [self::ACTOR_INDEX, self::ROLE_INDEX, self::TOPIC_INDEX, self::WEBSITE_INDEX, self::LIVE_INDEX];

    /** 站点地图页 `/map`（v10 `Make.php::map()`，）：单页，同 `HOME`。 */
    public const MAP = 'map';

    /** 剧情列表页 `/plot`（v10 `plot_index`，）：单页。 */
    public const PLOT_INDEX = 'plot_index';

    /** 剧情详情页 `/plot/{vod_id}`（v10 `plot_info`，）：目标是 `vod.has_plot=1` 的影片 id。 */
    public const PLOT = 'plot';

    /** RSS（v10 `rss`，）：目标是 RSS 变体（`RssFeedService::VARIANTS`），由任务的 `rss_variants` 给出。 */
    public const RSS = 'rss';

    /** 自定义页 `/label/{名}`（v10 `label`，）：目标是页名，由任务的 `labels` 给出，没有缺省。 */
    public const LABEL = 'label';

    /**
     * 目标来自任务自带清单（`rss_variants`/`labels`）而不是数据库主键的页型。`type_ids`/`category_ids`/`today` 对它们不适用。
     *
     * @var array<int, string>
     */
    public const NAMED_TARGET_TYPES = [self::RSS, self::LABEL];

    /**
     * 可以用 `category_ids` 按分类限定的详情页型：内容表带 `type_id` 列的那几个，
     * `plot` 查的是 `vod`。
     *
     * @var array<int, string>
     */
    public const CATEGORY_FILTERABLE_TYPES = ['vod', 'art', 'manga', 'actor', 'website', self::PLOT];

    /**
     * `HOME` + `TYPE` + `DETAIL_TYPES` + `LIST_TYPES`，`config.static.page_types`
     * 的合法取值全集。
     *
     * @var array<int, string>
     */
    public const ALL = [self::HOME, self::TYPE, ...self::DETAIL_TYPES, ...self::LIST_TYPES, self::MAP, self::PLOT_INDEX, self::PLOT, self::RSS, self::LABEL];

    /**
     * "单一页面，不按主键批量枚举目标"的页型集合（`HOME` + `LIST_TYPES`）。
     * `StaticWarmTaskService::registerTask()`/`targetIds()`/
     * `estimateTotal()`、`PageCachePrewarmAction::assertParam()` 四处共用，
     * 不各自维护一份可能漂移的判断。
     *
     * @var array<int, string>
     */
    public const SINGLE_TARGET_TYPES = [self::HOME, ...self::LIST_TYPES, self::MAP, self::PLOT_INDEX];

    private function __construct()
    {
    }

    public static function isValid(string $pageType): bool
    {
        return in_array($pageType, self::ALL, true);
    }

    /**
     * `config.static.page_types`（未显式传 `page_types` 时的缺省页型）能否取这个值：`label` 没有缺省目标（必须给 `labels`），
     * 放进缺省清单会让每次不带 `page_types` 的预热都 422，所以不允许。
     */
    public static function isDefaultable(string $pageType): bool
    {
        return self::isValid($pageType) && $pageType !== self::LABEL;
    }
}
