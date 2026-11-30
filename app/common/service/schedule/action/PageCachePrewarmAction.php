<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\rss\RssFeedService;
use app\common\service\seo\StaticPageTypes;
use app\common\service\seo\StaticWarmTaskService;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=page_cache_prewarm`（对应 v10 `application/admin/controller/
 * Make.php` 的 `make`：定时生成静态首页/分类页/详情页，由
 * `application/api/controller/Timming.php::make()` 转发 `controller(
 * 'admin/make')->make($output)`）。阶段 18U「静态生成」已合并进 main
 * （`app\common\service\seo\StaticWarmTaskService`/`app\common\job\Static\
 * WarmJob`/`app\common\service\seo\StaticPageTypes`），本类接入真实执行
 * 逻辑，与后台 `POST /admin/page-cache/warm`（{@see \app\admin\controller\
 * PageCache::warm()}）走同一条服务方法 `StaticWarmTaskService::
 * registerTask()`——互斥锁（`static_warm_lock`）、`static_disabled`、
 * `static_warm_already_running` 的语义完全一致，不另开一套判断。
 *
 * ## v10 `ac` 参数 → v11 页型/参数映射表（逐项核实 v10 `Make.php::make()`
 * 的 14 个 `ac` 分支，见类文档「v10 现状核实」；完整对照表 + 偏离理由另存
 *  第 13 节「范围外」）：
 *
 * | v10 `ac` | v10 用途 | v11 处置 |
 * |---|---|---|
 * | `index` | 生成首页 `index.html` | `page_types=['home']` |
 * | `type` | 按 `vodtype`/`arttype` 逐页生成分类列表页 | `page_types=['type']`，`type_ids` 对应 `vodtype`/`arttype`（分类 id 列表），不区分 vod/art——v11 分类页不按模块分表，同一套 `type` 页型 |
 * | `info` | 按 `ids`/`vodtype`/`arttype` 生成影片/文章详情页 | `page_types=['vod']` 或 `['art']`，`type_ids` 对应 `ids`（内容主键列表，即 `StaticWarmTaskService::targetIds()` 对详情页型的语义） |
 * | `topic_info` | 生成专题详情页 | `page_types=['topic']`，`type_ids` 对应专题 id 列表 |
 * | `actor_info` | 生成演员详情页 | `page_types=['actor']`，`type_ids` 对应演员 id 列表 |
 * | `role_info` | 生成角色详情页 | `page_types=['role']`，`type_ids` 对应角色 id 列表 |
 * | `map` | 生成站点地图 `map.html` | `page_types=['map']` |
 * | `rss` | 按 `ac2` 生成 RSS 变体 XML | `page_types=['rss']`，`rss_variants` 对应 `ac2` |
 * | `topic_index` | 生成专题列表页 | 阶段 19「前台内容列表页」计划任务包 19T 已交付对应路由/控制器（`GET /topic`），`page_types=['topic_index']`，无 `type_ids`（无主键概念，同 `home`，见 `StaticPageTypes::SINGLE_TARGET_TYPES`） |
 * | `actor_index`/`role_index` | 生成演员/角色列表页 | 同上，19T 已交付，`page_types=['actor_index']`/`['role_index']` |
 * | `label` | 按 `label` 参数逐个生成自定义页 | `page_types=['label']`，`labels` 对应 `label` |
 * | `plot_index`/`plot_info` | 生成剧情列表/详情页 | `page_types=['plot_index']`/`['plot']` |
 *
 * `info`/`plot_info` 带 `vodtype/arttype` 时对应 `category_ids`。
 * 以下两段是  之前的历史结论，`map`/`rss`/`label`/`plot` 部分已由上表取代。
 *
 * 综上：`StaticPageTypes::ALL` 全部 15 个取值（`home`/`type`/8 个详情
 * 页型/5 个列表页型）里，`home`/`type`/`vod`/`art`/`topic`/`actor`/`role`/
 * `topic_index`/`actor_index`/`role_index` 十个能对应到某个 v10 `ac`
 * （上表）；`manga`/`website`/`live`/`website_index`/`live_index` 五个是
 * v11 新增内容模块或 v11 原生新增列表页型，v10 没有对应模块、自然也没有
 * 对应 `ac`，属于"v11 原生新增能力"，不是本包引入的偏离——这五个页型能被
 * `page_cache_prewarm` 预热完全是复用既有的 `StaticWarmTaskService`/
 * `StaticPageTypes` 覆盖范围，本包没有为它们单独新增任何代码路径。v10
 * 有而 v11 没有页型/路由承接的 5 个 `ac` 值（`map`/`rss`/`label`/
 * `plot_index`/`plot_info`）不接入，站长在自定义定时任务的 `page_types`
 * 里也选不到对应取值（`StaticPageTypes::isValid()` 会拒绝）。
 *
 * ## 参数形状
 *
 * `devices`（阶段 18W-3b 新增，可选，缺省 `["pc"]`）：校验规则与
 * `page_types` 同形（非空列表、元素属于 `StaticWarmTaskService::
 * DEVICES_ALL`、不重复），与 `POST /admin/page-cache/warm` 共用同一条
 * `StaticWarmTaskService::registerTask()`，语义完全一致，不单独维护一份。
 *
 * `today`：布尔；与 `type_ids` 互斥。
 * 详情页型取当日更新的内容，`type` 页型取这些内容所属的分类，见 `StaticWarmTaskService::targetIds()`。
 *
 * `page_types`/`type_ids`/`force_refresh` 三个键的校验规则照抄
 * `app\common\validate\AdminStaticBuildValidate`（`POST /admin/page-cache/
 * warm` 用的那份），但**跨字段约束比它更严格**：`type_ids` 非空时本类
 * 要求同一次提交必须显式给出恰好一个非 `home` 的 `page_types` 元素，不
 * 允许像 `AdminStaticBuildValidate` 那样"缺省时取运行期
 * `config.static.page_types`"——那份校验发生在单次即时请求里，`type_ids`
 * 与生效的 `page_types` 是否匹配当场就能看到结果；而这里校验的是一份会
 * 被反复调度执行的存量配置，如果允许"缺省取运行期配置"，站长事后改了
 * `config.static.page_types` 默认值，这条已保存任务的实际行为会跟着悄悄
 * 改变且不会主动告警，不如在保存时就要求显式、自洽——出错更早、更
 * 可预测，同时避免"任务保存成功、但要等到真正调度执行才发现 `type_ids`
 * 与 `page_types` 不匹配"这种延迟到执行阶段才暴露的配置错误。
 *
 * `execute()` 直接转发到 `StaticWarmTaskService::registerTask()`：
 * `$requestedBy` 恒为 `null`（自动调度触发，不代表任何一个管理员的操作，
 * 落库后 `static_warm_task.requested_by` 为 `null`，同 `POST /admin/
 * page-cache/warm` 里 `$requestedBy` 取当前登录管理员 id 的语义相对
 * ——那边"谁触发的"有意义，这里没有）。`registerTask()` 抛出的
 * `static_disabled`/`static_warm_already_running`/`validation_failed`
 * 一律原样向上抛——`RunJob` 顶层 `try/catch(Throwable)` 会把异常消息
 * （即 `ErrorCode` 的字符串取值）写进 `custom_schedule_task.last_error`
 * 并记 `last_status=failed`，站长能直接看懂失败原因，不是静默成功也不是
 * 笼统的"未知错误"。**已有预热在跑时本次如何处置**：v10 没有类似的互斥
 * 场景（`make` 各次调用各自独立生成文件，从不互斥），此处没有先例可循，
 * 选择"如实记一次失败并写明 `static_warm_already_running`"，不静默跳过
 * 也不排队等待——与后台手动点「预热」按钮撞上正在跑的任务时的用户体感
 * 一致（都是直接告知"已有一个在跑"），调度层面下一次到期时会自然重试。
 */
final class PageCachePrewarmAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    /** @var array<int, string> */
    private const ALLOWED_KEYS = ['page_types', 'type_ids', 'force_refresh', 'devices', 'site_ids', 'today', 'category_ids', 'labels', 'rss_variants', 'unmade', 'vod_pages', 'then_types'];

    /** @var array<int, string> */
    private const ALLOWED_DEVICES = [StaticWarmTaskService::DEVICE_PC, StaticWarmTaskService::DEVICE_WAP];

    private const MAX_PAGE_TYPES = 10;

    private const MAX_TYPE_IDS = 1000;

    /** 阶段 18W-5：`site_ids` 形状上限，与 `AdminStaticBuildValidate::$rule['site_ids']` 同一份约束。 */
    private const MAX_SITE_IDS = 1000;

    public function __construct(private readonly StaticWarmTaskService $staticWarmTaskService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $normalized = [];

        if (array_key_exists('page_types', $raw)) {
            $normalized['page_types'] = $this->assertPageTypes($raw['page_types']);
        }

        if (array_key_exists('type_ids', $raw)) {
            $normalized['type_ids'] = $this->assertTypeIds($raw['type_ids']);

            // 见类文档「参数形状」：本类比 AdminStaticBuildValidate 更严格，
            // type_ids 非空时必须同一次提交显式给出恰好一个不属于
            // `StaticPageTypes::SINGLE_TARGET_TYPES`（`home` 与阶段 19T
            // 新增的五个列表页型，均无主键概念）的 page_types 元素，不允许
            // 缺省取运行期配置默认值。
            $pageTypes = $normalized['page_types'] ?? null;
            if ($pageTypes === null || count($pageTypes) !== 1
                                    || in_array($pageTypes[0], StaticPageTypes::SINGLE_TARGET_TYPES, true)
                                    || in_array($pageTypes[0], StaticPageTypes::NAMED_TARGET_TYPES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $normalized['force_refresh'] = array_key_exists('force_refresh', $raw)
            ? $this->assertBoolValue($raw['force_refresh'])
            : false;

        if (array_key_exists('devices', $raw)) {
            $normalized['devices'] = $this->assertDevices($raw['devices']);
        }

        if (array_key_exists('site_ids', $raw)) {
            $normalized['site_ids'] = $this->assertSiteIds($raw['site_ids']);
        }

        // ：`today`（只预热当日更新的内容，v10 `Make.php` 的 `ac2=day`）。与 `type_ids` 互斥，
        // 保存时就拒绝，不拖到执行时才发现（同 `type_ids` 与 `page_types` 一致性的既定处理）。
        if (array_key_exists('today', $raw)) {
            $normalized['today'] = $this->assertBoolValue($raw['today']);
            if ($normalized['today'] && array_key_exists('type_ids', $normalized)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        // ：分类限定、自定义页名、RSS 变体。与 `page_types` 的配对关系在保存时就校验（同 `type_ids` 的既定处理），
        // 规则与 `StaticWarmTaskService::registerTask()` 同一份——这里要求 `page_types` 显式给出，不取运行期缺省。
        $pageTypes = $normalized['page_types'] ?? [];
        if (array_key_exists('category_ids', $raw)) {
            $normalized['category_ids'] = $this->assertTypeIds($raw['category_ids']);
            if ($pageTypes === [] || array_key_exists('type_ids', $normalized) || array_diff($pageTypes, StaticPageTypes::CATEGORY_FILTERABLE_TYPES) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        $wantsLabel = in_array(StaticPageTypes::LABEL, $pageTypes, true);
        if (array_key_exists('labels', $raw) !== $wantsLabel) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($wantsLabel) {
            $normalized['labels'] = $this->assertStringList($raw['labels'], static fn (string $v): bool => preg_match('/^[A-Za-z0-9_-]{1,60}\z/', $v) === 1, 200);
        }
        if (array_key_exists('rss_variants', $raw)) {
            if (!in_array(StaticPageTypes::RSS, $pageTypes, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $normalized['rss_variants'] = $this->assertStringList($raw['rss_variants'], static fn (string $v): bool => in_array($v, RssFeedService::VARIANTS, true), count(RssFeedService::VARIANTS));
        }

        // ：未生成（v10 `ac2=nomake`）、影片附带页、接着预热分类页（v10 `jump=1`），配对规则同 `registerTask()`。
        if (array_key_exists('unmade', $raw)) {
            $normalized['unmade'] = $this->assertBoolValue($raw['unmade']);
            if ($normalized['unmade'] && ($pageTypes === [] || ($normalized['today'] ?? false) || array_key_exists('type_ids', $normalized)
                                                            || array_diff($pageTypes, StaticWarmTaskService::MADE_AT_TYPES) !== [])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if (array_key_exists('vod_pages', $raw)) {
            if (!in_array('vod', $pageTypes, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $normalized['vod_pages'] = $this->assertStringList($raw['vod_pages'], static fn (string $v): bool => in_array($v, StaticWarmTaskService::VOD_PAGES, true), count(StaticWarmTaskService::VOD_PAGES));
        }
        if (array_key_exists('then_types', $raw)) {
            $normalized['then_types'] = $this->assertBoolValue($raw['then_types']);
            if ($normalized['then_types'] && !array_key_exists('category_ids', $normalized)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return $normalized;
    }

    /**
     * 非空、不重复、元素都满足 `$valid` 的字符串列表。
     *
     * @param callable(string): bool $valid
     *
     * @return array<int, string>
     */
    private function assertStringList(mixed $raw, callable $valid, int $max): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > $max || count($raw) !== count(array_unique($raw, SORT_REGULAR))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($raw as $value) {
            if (!is_string($value) || !$valid($value)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return $raw;
    }

    public function execute(array $param): array
    {
        /** @var array<int, string>|null $pageTypes */
        $pageTypes = $param['page_types'] ?? null;
        /** @var array<int, int>|null $typeIds */
        $typeIds = $param['type_ids'] ?? null;
        /** @var array<int, string>|null $devices */
        $devices = $param['devices'] ?? null;
        /** @var array<int, int>|null $siteIds */
        $siteIds = $param['site_ids'] ?? null;

        $result = $this->staticWarmTaskService->registerTask(
            null,
            $pageTypes,
            $typeIds,
            (bool) $param['force_refresh'],
            $devices,
            $siteIds,
            (bool) ($param['today'] ?? false),
            $param['category_ids'] ?? null,
            $param['labels']       ?? null,
            $param['rss_variants'] ?? null,
            (bool) ($param['unmade'] ?? false),
            $param['vod_pages'] ?? null,
            (bool) ($param['then_types'] ?? false),
        );

        return ['static_warm_task_id' => $result['id'], 'status' => $result['status']];
    }

    /**
     * @return array<int, string>
     */
    private function assertPageTypes(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > self::MAX_PAGE_TYPES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($raw as $pageType) {
            if (!is_string($pageType) || !StaticPageTypes::isValid($pageType)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($raw) !== count(array_unique($raw))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $raw;
    }

    /**
     * @return array<int, int>
     */
    private function assertTypeIds(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > self::MAX_TYPE_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = [];
        foreach ($raw as $id) {
            if (!$this->strictPosInt($id)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    private function assertBoolValue(mixed $raw): bool
    {
        if (!is_bool($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $raw;
    }

    /**
     * `devices`（阶段 18W-3b，对应 v10 `Make.php` 的 `ac2=wap`）：形状规则
     * 与 `page_types` 一致（非空列表、元素属于取值域、不重复），取值域是
     * `StaticWarmTaskService::DEVICES_ALL`，业务层（是否真的产出手机模板
     * 预热）仍在 `StaticWarmTaskService::registerTask()`/`WarmJob` 判定，
     * 这里只做形状校验。
     *
     * @return array<int, string>
     */
    private function assertDevices(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > count(self::ALLOWED_DEVICES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($raw as $device) {
            if (!is_string($device) || !in_array($device, self::ALLOWED_DEVICES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($raw) !== count(array_unique($raw))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $raw;
    }

    /**
     * `site_ids`（阶段 18W-5，可选，缺省全部站点）：形状规则与
     * `type_ids` 同形（非空列表、元素非负整数、不重复），`0` 代表默认
     * 站点；是否存在/是否启用留给 `StaticWarmTaskService::
     * assertSiteIdsValid()` 校验，与 `POST /admin/page-cache/warm` 共用
     * 同一条 `registerTask()`，语义完全一致。
     *
     * @return array<int, int>
     */
    private function assertSiteIds(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > self::MAX_SITE_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = [];
        foreach ($raw as $id) {
            if (!$this->strictUint($id)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[] = (int) $id;
        }

        if (count($ids) !== count(array_unique($ids))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $ids;
    }
}
