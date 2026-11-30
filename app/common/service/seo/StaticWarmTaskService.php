<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Static\WarmJob;
use app\common\service\ConfigService;
use app\common\service\rss\RssFeedService;
use app\common\service\SiteResolver;
use app\common\service\TypeVisibilityService;
use RuntimeException;
use think\facade\Db;
use think\facade\Queue;

/**
 * 静态生成（阶段 18U，方案 B）任务登记 + 状态机 + 只读查询，写法照抄
 * 12D `BackupTaskService`「登记任务 + 队列 + 轮询」的既定范式（验收方
 * 决定采用），并发保护照抄 `ScheduleService::trigger()`「单行锁 +
 * 看门狗复位」的既定范式（`static_warm_lock` 只有一行，不像
 * `schedule_lock` 按注册表 key 各开一行——预热任务只有一种）。
 *
 * 真正的渲染/写缓存在 `app\common\job\Static\WarmJob`（队列
 * `static.warm`），本类只负责「登记任务行 + 抢锁 + 投递队列 + 只读查询 +
 * 状态机的条件更新」。
 *
 * **产物不是文件**：本类不碰对象存储，也不碰 14D 遗留的 `static:build`
 * 命令/`StaticBuildService`（两者共用同一个 `static` 配置 scope，但消费
 * 的键不同，互不调用，见 `ConfigService::SCOPES['static']` 注释）。
 *
 * ## 站点范围（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
 * 集成、预热与推送按站点扇出」，验收方决定第 5 条）
 *
 * 预热任务不再只服务默认站点：`site_ids` 缺省（`null`）时按"默认站点 +
 * 每个当前启用的 `site` 行"逐站执行（真正的逐站遍历、每站各自解析
 * canonical 域名/模板包/`html_dir` 在 `app\common\job\Static\WarmJob`，
 * 本类只负责登记时的形状校验 + `total_planned` 估算的站点扇出倍数，见
 * {@see assertSiteIdsValid()}/{@see siteFanout()}）；非空时限定这次任务
 * 只覆盖清单里的站点（`0`=默认站点）。零配置场景（没有任何 `site` 行）
 * 下"全部站点"就是"只有默认站点"，与本参数新增前逐字节一致。
 */
final class StaticWarmTaskService
{
    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    /**
     * 设备维度（阶段 18W-3b，对应 v10 `Make.php` 的 `ac2=wap`，见
     * `app\common\job\Static\WarmJob` 类文档「设备维度」一节）。
     * `DEVICE_PC` 恒会被预热；`DEVICE_WAP` 是否真的产出第二遍预热取决于
     * 站点是否配置了手机模板（`WarmJob::fire()` 运行时判定，登记时无法
     * 提前知道，见 `wap_skip_reason`）。
     */
    public const DEVICE_PC = 'pc';

    public const DEVICE_WAP = 'wap';

    /** @var array<int, string> */
    public const DEVICES_ALL = [self::DEVICE_PC, self::DEVICE_WAP];

    /** 与 `ScheduleService::WATCHDOG_TIMEOUT_SECONDS` 同一量级（30 分钟），看门狗复位的判据。 */
    private const WATCHDOG_TIMEOUT_SECONDS = 1800;

    private const TABLE = 'static_warm_task';

    private const LOCK_TABLE = 'static_warm_lock';

    private const LOCK_KEY = 'static_warm';

    /**
     * 内容详情页型对应的数据表 + 可见性过滤条件（同 `StaticBuildService::
     * fetchBatch()`「`status`/`recycled_at` 过滤是内容可见性红线」既定
     * 口径：产物一旦写入共享缓存，不再经过应用层可见性判断，这里必须
     * 跟内容域公开查询同一套过滤条件）。`live` 没有回收站，不含
     * `recycled_at`（同 `StaticPageTypes` 类文档核实结论）。
     *
     * @var array<string, bool>
     */
    private const RECYCLABLE_DETAIL_TABLES = [
        'vod'     => true,
        'art'     => true,
        'manga'   => true,
        'actor'   => true,
        'role'    => true,
        'topic'   => true,
        'website' => true,
        'live'    => false,
    ];

    /**
     * 带 `type_id` 列（因而能反推出所属分类）的内容表，`today` 范围下 `type` 页型的目标就从这些表里取
     * （`role`/`topic`/`live` 没有 `type_id`，核实自各表迁移）。
     *
     * @var array<int, string>
     */
    private const TYPED_CONTENT_TABLES = ['vod', 'art', 'manga', 'actor', 'website'];

    /**
     * `site_ids` 元素约定（阶段 18W-5，见 {@see assertSiteIdsValid()}）：
     * `0` 代表默认站点。
     */
    private const DEFAULT_SITE_MARKER = 0;

    /**
     * 有 `made_at`（静态页生成时间，v10 `*_time_make`）列的详情页型（，核实自各表迁移；`live` 没有该列，`plot` 是 `vod` 的
     * 另一种页，v10 `plot_info` 也不写 `vod_time_make`）。`unmade` 只能配这些页型，预热成功后回写 `made_at`。
     *
     * @var array<int, string>
     */
    public const MADE_AT_TYPES = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website'];

    /**
     * 影片附带预热的页：每集播放页、每集下载页、
     * 影片角色页、影片剧情页。
     *
     * @var array<int, string>
     */
    public const VOD_PAGES = ['play', 'down', 'role', 'plot'];

    /** `category_ids`/`labels` 单次上限，与 `type_ids` 同一量级。 */
    private const MAX_CATEGORY_IDS = 1000;

    private const MAX_LABELS = 200;

    /** 自定义页名，与 `app\web\controller\Label::show()` 的路由校验同一条规则。 */
    private const LABEL_PATTERN = '/^[A-Za-z0-9_-]{1,60}\z/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SiteResolver $siteResolver,
        private readonly StaticListPageCounter $listPageCounter,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * `POST /admin/static/build`。`$pageTypes` 为 `null` 时取
     * `config.static.page_types`；`$typeIds` 非 `null` 时要求最终生效的
     * `$pageTypes` 恰好一个元素且不属于 `StaticPageTypes::
     * SINGLE_TARGET_TYPES`（`home` 与阶段 19T 新增的五个列表页型——一次
     * 任务只能针对单一页型指定目标子集，见类文档「产物范围」——避免
     * "type_ids 对哪个页型生效"产生歧义；`home`/列表页型本身没有主键
     * 概念，`type_ids` 对它们无意义）。
     *
     * @param array<int, string>|null $pageTypes
     * @param array<int, int>|null    $typeIds
     * @param array<int, string>|null $devices `null` 时默认 `["pc"]`（改造前的隐含行为，见类文档「设备维度」）；
     *                                          非空时元素必须 ⊆ {`pc`,`wap`}、不重复
     * @param bool                    $today   ：只预热当日更新的内容（v10 `Make.php` 的 `ac2=day`），
     *                                          与 `$typeIds` 互斥，见 {@see targetIds()}
     * @param array<int, int>|null    $siteIds 阶段 18W-5「多站 SEO 集成、预热与推送按站点扇出」新增，
     *                                          `null` 时默认全部站点（改造前的隐含行为，等价于"只有默认站点"，
     *                                          见类文档「站点范围」）；非空时元素须为 `0`（默认站点）或已存在且
     *                                          启用的 `site.id`，不重复
     * @param array<int, int>|null    $categoryIds ：详情页按分类限定（v10 `info`/`plot_info` 的 `vodtype/arttype`），
     *                                          页型须全部属于 `StaticPageTypes::CATEGORY_FILTERABLE_TYPES`，与 `$typeIds` 互斥，可与 `$today` 同用
     * @param array<int, string>|null $labels  ：`label` 页型的页名清单，页型含 `label` 时必填、不含时不得给
     * @param array<int, string>|null $rssVariants ：`rss` 页型的变体清单，缺省 `["index"]`；页型不含 `rss` 时不得给
     * @param bool                    $unmade     ：只预热未生成/更新后未生成的内容（v10 `ac2=nomake`）；页型须全部属于
     *                                          {@see MADE_AT_TYPES}，与 `$today`、`$typeIds` 互斥
     * @param array<int, string>|null $vodPages   ：影片附带预热的页（{@see VOD_PAGES} 子集），页型须含 `vod`
     * @param bool                    $thenTypes  ：详情预热完接着预热 `$categoryIds` 分类页（v10 `jump=1`），须带 `$categoryIds`
     *
     * @return array<string, mixed>
     *
     * @throws ApiException static_disabled / validation_failed / static_warm_already_running
     */
    public function registerTask(
        ?int $requestedBy,
        ?array $pageTypes,
        ?array $typeIds,
        bool $forceRefresh,
        ?array $devices = null,
        ?array $siteIds = null,
        bool $today = false,
        ?array $categoryIds = null,
        ?array $labels = null,
        ?array $rssVariants = null,
        bool $unmade = false,
        ?array $vodPages = null,
        bool $thenTypes = false,
    ): array {
        $static = $this->configService->get('static');
        if ($static['enabled'] !== true) {
            throw new ApiException(ErrorCode::StaticDisabled);
        }

        /** @var array<int, string> $resolvedPageTypes */
        $resolvedPageTypes = $pageTypes ?? (array) $static['page_types'];
        $this->assertPageTypesValid($resolvedPageTypes);

        if ($typeIds !== null && (count($resolvedPageTypes) !== 1
            || in_array($resolvedPageTypes[0], StaticPageTypes::SINGLE_TARGET_TYPES, true)
            || in_array($resolvedPageTypes[0], StaticPageTypes::NAMED_TARGET_TYPES, true))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $categoryIds = $this->assertCategoryIdsValid($categoryIds, $resolvedPageTypes, $typeIds);
        $labels      = $this->assertLabelsValid($labels, $resolvedPageTypes);
        $rssVariants = $this->assertRssVariantsValid($rssVariants, $resolvedPageTypes);

        // `today`（当日更新范围）与 `type_ids`（显式指定目标主键）是两种互斥的选目标方式。
        if ($today && $typeIds !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertMakeOptionsValid($resolvedPageTypes, $typeIds, $today, $categoryIds, $unmade, $vodPages, $thenTypes);
        $vodPages = $vodPages !== null ? array_values(array_unique($vodPages)) : null;

        $resolvedDevices = $this->assertDevicesValid($devices);
        $resolvedSiteIds = $this->assertSiteIdsValid($siteIds);

        $now          = date('Y-m-d H:i:s');
        $siteFanout   = $this->siteFanout($resolvedSiteIds);
        $totalPlanned = $this->estimateTotal($resolvedPageTypes, $typeIds, $static, $resolvedDevices, $today, $categoryIds, $labels, $rssVariants, $unmade, $thenTypes) * $siteFanout;

        $taskId = Db::transaction(function () use ($requestedBy, $resolvedPageTypes, $typeIds, $forceRefresh, $today, $resolvedDevices, $resolvedSiteIds, $totalPlanned, $now, $categoryIds, $labels, $rssVariants, $unmade, $vodPages, $thenTypes): int {
            $lock = Db::name(self::LOCK_TABLE)->where('lock_key', self::LOCK_KEY)->lock(true)->find();
            if ($lock === null) {
                // 理论上到不了：static_warm_lock 由迁移播种唯一一行，同
                // ScheduleService::trigger() 对 schedule_lock 缺行的既定处理。
                throw new RuntimeException('static_warm_lock 缺少唯一一行，迁移未正确执行');
            }

            if ($lock['status'] === 'running') {
                /** @var array<string, mixed>|null $current */
                $current = $lock['current_task_id'] !== null
                    ? Db::name(self::TABLE)->where('id', $lock['current_task_id'])->find()
                    : null;

                // ：详情页型不再截断，大站一次任务可能跑很久——按「最后一次进展」（`progress_at`，每处理一个目标刷新）判定，
                // 不按开始时间，否则仍在推进的长任务会被误判超时、与新任务并发。
                $stuck = $current !== null
                    && (int) $current['status'] === self::STATUS_RUNNING
                    && strtotime((string) ($current['progress_at'] ?? $current['started_at'] ?? $current['created_at'])) < time() - self::WATCHDOG_TIMEOUT_SECONDS;

                if (!$stuck) {
                    throw new ApiException(ErrorCode::StaticWarmAlreadyRunning);
                }

                Db::name(self::TABLE)->where(['id' => $current['id'], 'status' => self::STATUS_RUNNING])->update([
                    'status'        => self::STATUS_FAILED,
                    'finished_at'   => $now,
                    'error_message' => '看门狗判定超时：任务运行超过 ' . self::WATCHDOG_TIMEOUT_SECONDS . ' 秒无进展，自动置为失败',
                ]);
            }

            $id = (int) Db::name(self::TABLE)->insertGetId([
                'status'        => self::STATUS_QUEUED,
                'requested_by'  => $requestedBy,
                'page_types'    => json_encode($resolvedPageTypes, JSON_UNESCAPED_UNICODE),
                'type_ids'      => $typeIds     !== null ? json_encode($typeIds, JSON_UNESCAPED_UNICODE) : null,
                'category_ids'  => $categoryIds !== null ? json_encode($categoryIds, JSON_UNESCAPED_UNICODE) : null,
                'labels'        => $labels      !== null ? json_encode($labels, JSON_UNESCAPED_UNICODE) : null,
                'rss_variants'  => $rssVariants !== null ? json_encode($rssVariants, JSON_UNESCAPED_UNICODE) : null,
                'devices'       => json_encode($resolvedDevices, JSON_UNESCAPED_UNICODE),
                'site_ids'      => $resolvedSiteIds !== null ? json_encode($resolvedSiteIds, JSON_UNESCAPED_UNICODE) : null,
                'force_refresh' => $forceRefresh ? 1 : 0,
                'today'         => $today ? 1 : 0,
                'unmade'        => $unmade ? 1 : 0,
                'vod_pages'     => $vodPages !== null ? json_encode($vodPages, JSON_UNESCAPED_UNICODE) : null,
                'then_types'    => $thenTypes ? 1 : 0,
                'total_planned' => $totalPlanned,
                'success_count' => 0,
                'failed_count'  => 0,
                'created_at'    => $now,
            ]);

            Db::name(self::LOCK_TABLE)->where('lock_key', self::LOCK_KEY)->update([
                'status'          => 'running',
                'current_task_id' => $id,
                'updated_at'      => $now,
            ]);

            return $id;
        });

        Queue::push(WarmJob::class, ['task_id' => $taskId], 'static.warm');

        return $this->detail($taskId);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name(self::TABLE);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function detail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * `WarmJob::fire()` 出队时的条件更新：`queued -> running`。未生效
     * （已被另一次投递处理过，或任务不存在）返回 `false`，调用方应直接
     * 跳过、不重复处理——同 12D `BackupTaskService::tryStart()` 的既定
     * 写法，但本包不做 `claim()` 那一层"崩溃后安全重来"的裁决：预热失败
     * 的代价远小于备份/还原（重新触发一次新任务即可，不存在"已导出到一半
     * 的文件"这类需要清理的中间状态），保持简单。已知限制：Job 所在
     * worker 被杀时，任务会永久卡在 `running`（`static_warm_lock` 同时
     * 卡在 `running`），要等看门狗超时（30 分钟）后由下一次
     * `registerTask()` 调用自动复位，本身不会自动重跑。
     */
    public function tryStart(int $id): bool
    {
        $affected = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => date('Y-m-d H:i:s')]);

        return $affected > 0;
    }

    /**
     * `WarmJob` 每成功预热一个目标调用一次，条件更新自增，反映"已经真正
     * 落地"的数量（18K-B 独立审核返工项 1 的既定教训：不能等整批跑完才
     * 一次性写总数）。
     */
    public function incrementSuccess(int $id): void
    {
        Db::name(self::TABLE)->where('id', $id)->update(['success_count' => Db::raw('success_count + 1'), 'progress_at' => date('Y-m-d H:i:s')]);
    }

    public function incrementFailed(int $id): void
    {
        Db::name(self::TABLE)->where('id', $id)->update(['failed_count' => Db::raw('failed_count + 1'), 'progress_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * `WarmJob` 请求了 `wap` 设备但本次（对某个站点目标）未产出第二遍
     * 预热时调用——站点未配置任何手机呈现能力（`mob_template_dir`/
     * `template.mobile_active` 均为空，也没有绑定独立 WAP 域名），或
     * 域名状态在预热期间发生了并发变化（防御性检查，理论不会发生），
     * 见 `WarmJob` 类文档「设备维度」。**阶段 18W-5 起，"站点绑定了独立
     * WAP 域名"不再是跳过原因**——那种情况现在会直接预热该 WAP 域名。
     * 多个站点目标各自被跳过时，`WarmJob` 会把多条原因拼接成一段文本
     * 再调用一次本方法（不是每次都覆盖调用），见该类文档「站点扇出」。
     * 与 `incrementSuccess()`/`incrementFailed()` 不同，这不是"某个目标
     * 失败"，是"这个站点的手机呈现这个维度从一开始就不适用"，因此单独
     * 一列而不是计入 `failed_count`——计入 `failed_count` 会让轮询方
     * 误以为渲染出错，实际是配置上根本没有可预热的手机模板。
     */
    public function markWapSkipped(int $id, string $reason): void
    {
        Db::name(self::TABLE)->where('id', $id)->update(['wap_skip_reason' => $reason]);
    }

    /**
     * `WarmJob` 处理完全部目标（无论有没有失败项）后调用，任务整体标记
     * `done` 并释放 `static_warm_lock`。单个目标失败不影响任务整体状态
     * ——`failed_count` 已经反映了失败数量，任务本身"跑完了"就是 `done`。
     */
    public function markDone(int $id): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update(['status' => self::STATUS_DONE, 'finished_at' => $now]);
        $this->releaseLock($id, $now);
    }

    /**
     * 任务整体失败（如渲染前置条件检查失败，不是单个目标失败）时调用。
     */
    public function markFailed(int $id, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TABLE)->where('id', $id)->update(['status' => self::STATUS_FAILED, 'finished_at' => $now, 'error_message' => $message]);
        $this->releaseLock($id, $now);
    }

    /**
     * `$pageType` 在本次任务里要处理的目标清单：
     * - `home`、以及阶段 19「前台内容列表页」计划任务包 19T 新增的五个
     *   列表页型（`StaticPageTypes::SINGLE_TARGET_TYPES`）：固定 `[null]`
     *   （唯一一个目标，没有主键概念——`Actor::index()` 等列表页控制器
     *   方法不接受 `id` 参数）。
     * - `type`：`type.id` 列表——`type_ids` 非空时直接用（已在
     *   `registerTask()` 校验过页型单一性），否则取当前可见分类前
     *   `default_limit_type` 行。
     * - 详情页型：全部目标主键，不截断（，v10 `info`/`actor_info`/`role_info` 按 `makesize` 一批批取到全部；
     *   `default_limit_detail` 的语义随之改为每批条数，见 {@see targetIdBatches()}）。
     *
     * `$today`：
     * 详情页型只取 `updated_at` 落在今日范围的内容；`type` 页型取这些当日更新内容所属的去重分类
     * （v10 `updateToday('type')`；v11 的 `type` 页型不分模块，取各模块并集，见 {@see todayTypeIds()}）。
     * `home` 与五个列表页型是单目标页，`$today` 对它们无影响。
     *
     * @param array<int, int>|null $typeIds
     * @param array<int, int>|null $categoryIds 
     *
     * @return array<int, int|null>
     */
    public function targetIds(string $pageType, ?array $typeIds, bool $today = false, ?array $categoryIds = null, bool $unmade = false): array
    {
        if (in_array($pageType, StaticPageTypes::SINGLE_TARGET_TYPES, true)) {
            return [null];
        }

        if ($typeIds !== null) {
            return array_values(array_map(static fn (mixed $v): int => (int) $v, $typeIds));
        }

        if ($pageType === StaticPageTypes::TYPE) {
            $limit = (int) $this->configService->get('static')['default_limit_type'];
            if ($today) {
                return array_slice($this->todayTypeIds(), 0, $limit);
            }

            /** @var array<int, int> $ids */
            $ids = $this->targetQuery($pageType, false, $categoryIds)->order('id', 'asc')->limit($limit)->column('id');

            return $ids;
        }

        $ids = [];
        foreach ($this->targetIdBatches($pageType, null, $today, $categoryIds, $unmade) as $batch) {
            array_push($ids, ...$batch);
        }

        return $ids;
    }

    /**
     * 详情页型的目标主键，按主键游标分批：每批 `static.default_limit_detail` 条（v10 `app.makesize`），直到取完——不截断，
     * 也不一次把全部主键读进内存。`$typeIds` 给定时按它分批。游标按主键递增，所以 `WarmJob` 每批回写 `made_at` 不影响 `$unmade` 的后续批次。
     *
     * @param array<int, int>|null $typeIds
     * @param array<int, int>|null $categoryIds
     *
     * @return \Generator<int, array<int, int>>
     */
    public function targetIdBatches(string $pageType, ?array $typeIds, bool $today = false, ?array $categoryIds = null, bool $unmade = false): \Generator
    {
        $size = max(1, (int) $this->configService->get('static')['default_limit_detail']);

        if ($typeIds !== null) {
            foreach (array_chunk(array_map('intval', $typeIds), $size) as $chunk) {
                yield $chunk;
            }

            return;
        }

        $last = 0;
        while (true) {
            /** @var array<int, int|string> $column */
            $column = $this->targetQuery($pageType, $today, $categoryIds, $unmade)->where('id', '>', $last)->order('id', 'asc')->limit($size)->column('id');
            if ($column === []) {
                return;
            }
            $ids = array_map('intval', $column);
            yield $ids;
            if (count($ids) < $size) {
                return;
            }
            $last = $ids[count($ids) - 1];
        }
    }

    /**
     * 预热成功的内容回写 `made_at`。只写 {@see MADE_AT_TYPES}；`Db` 直接写，
     * 不改 `updated_at`、不触发页面缓存失效与搜索同步（生成时间不是内容变更）。
     *
     * @param array<int, int> $ids
     */
    public function markMade(string $pageType, array $ids): void
    {
        if ($ids === [] || !in_array($pageType, self::MADE_AT_TYPES, true)) {
            return;
        }
        Db::name($pageType)->whereIn('id', $ids)->update(['made_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * `type` 与有主键的详情页型的候选目标查询（`targetIds()`/`estimateTotal()` 共用，不各自拼一份）：启用、未回收；`$today` 限当日更新；
     * `$categoryIds`限 `type_id IN`。`plot`（剧情详情）查 `vod`，另加 `has_plot=1`，分类照 v10 `plot_info` 按
     * `type_id|type_id_1 IN`（`application/admin/controller/Make.php` `plot_info()`）。
     *
     * `$unmade`：`made_at` 为空或早于 `updated_at`。
     *
     * @param array<int, int>|null $categoryIds
     */
    private function targetQuery(string $pageType, bool $today, ?array $categoryIds, bool $unmade = false): \think\db\Query
    {
        $table = match ($pageType) {
            StaticPageTypes::TYPE => 'type',
            StaticPageTypes::PLOT => 'vod',
            default               => $pageType,
        };
        /** @var \think\db\Query $query */
        $query = Db::name($table)->where('status', 1);
        if ($pageType !== StaticPageTypes::TYPE && (self::RECYCLABLE_DETAIL_TABLES[$table] ?? false)) {
            $query->whereNull('recycled_at');
        }
        if ($pageType === StaticPageTypes::PLOT) {
            $query->where('has_plot', 1);
        }
        // ：禁用分类（含父分类禁用的子分类）下的内容详情页不生成（同 #1700，详情已 404）。
        $this->typeVisibility->excludeDisabledFor($table, $query);
        if ($today) {
            self::applyTodayRange($query);
        }
        if ($unmade) {
            $query->where(static function (\think\db\Query $q): void {
                $q->whereNull('made_at')->whereOr('made_at', '<', Db::raw('`updated_at`'));
            });
        }
        if ($categoryIds !== null) {
            if ($pageType === StaticPageTypes::PLOT) {
                $query->where(static function (\think\db\Query $q) use ($categoryIds): void {
                    $q->whereIn('type_id', $categoryIds)->whereOr('type_id_1', 'in', $categoryIds);
                });
            } else {
                $query->whereIn('type_id', $categoryIds);
            }
        }

        return $query;
    }

    /**
     * 「当日更新」的 `updated_at` 范围（左闭右开 `[今日 00:00:00, 次日 00:00:00)`，服务器本地时区；与
     * `SeoPushService::todayRange()` 同一口径——全仓库「今天」都来自 PHP 进程时区，`config.site` 没有独立时区键）。
     *
     * @param \think\db\Query $query
     */
    private static function applyTodayRange(\think\db\Query $query): void
    {
        $todayStart    = date('Y-m-d 00:00:00');
        $tomorrowStart = date('Y-m-d 00:00:00', (int) strtotime('+1 day', (int) strtotime($todayStart)));

        $query->where('updated_at', '>=', $todayStart)->where('updated_at', '<', $tomorrowStart);
    }

    /**
     * `type` 页型在「今日更新」下的目标：各带 `type_id` 的内容表（`vod/art/manga/actor/website`；`role/topic/live`
     * 没有 `type_id` 列）里当日更新、启用、未回收的内容所属的去重分类，且分类本身启用；按 `type.id` 升序。
     *
     * @return array<int, int>
     */
    private function todayTypeIds(): array
    {
        $typeIds = [];
        foreach (self::TYPED_CONTENT_TABLES as $table) {
            /** @var \think\db\Query $query */
            // TYPED_CONTENT_TABLES 里的五张表都有回收站（`recycled_at`）。
            $query = Db::name($table)->where('status', 1)->whereNull('recycled_at');
            $this->typeVisibility->excludeDisabledFor($table, $query);
            self::applyTodayRange($query);

            foreach ($query->distinct(true)->column('type_id') as $typeId) {
                $typeIds[(int) $typeId] = true;
            }
        }

        if ($typeIds === []) {
            return [];
        }

        /** @var array<int, int> $enabled */
        $enabled = Db::name('type')->whereIn('id', array_keys($typeIds))->where('status', 1)->order('id', 'asc')->column('id');

        return array_map('intval', $enabled);
    }

    /**
     * `type` 页型的目标是 `type.id`，但 `Type::show()` 按 `en` 定位——本方法
     * 把 id 批量翻译成 `en`，不存在的 id 被静默丢弃（`WarmJob` 据此少处理
     * 一个目标，不计入失败，因为它本来就不该出现在目标清单里；只会发生在
     * `type_ids` 引用了不存在/已被删除的分类这种调用方输入过期的场景）。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string> id => en
     */
    public function typeEnByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, array{id: int, en: string}> $rows */
        $rows = Db::name('type')->whereIn('id', $ids)->field(['id', 'en'])->select()->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = (string) $row['en'];
        }

        return $map;
    }

    private function releaseLock(int $taskId, string $now): void
    {
        Db::name(self::LOCK_TABLE)
            ->where(['lock_key' => self::LOCK_KEY, 'current_task_id' => $taskId])
            ->update(['status' => 'idle', 'current_task_id' => null, 'updated_at' => $now]);
    }

    /**
     *  三个选项的页型配对：`unmade` 只配有 `made_at` 的详情页型、与 `today`/`type_ids` 互斥（v10 `ac2` 只能取一个值）；
     * `vod_pages` 必须是 {@see VOD_PAGES} 的非空子集且页型含 `vod`；`then_types` 必须带 `category_ids`。
     *
     * @param array<int, string>     $pageTypes
     * @param array<int, int>|null   $typeIds
     * @param array<int, int>|null   $categoryIds
     * @param array<int, mixed>|null $vodPages
     */
    private function assertMakeOptionsValid(array $pageTypes, ?array $typeIds, bool $today, ?array $categoryIds, bool $unmade, ?array $vodPages, bool $thenTypes): void
    {
        if ($unmade && ($today || $typeIds !== null || array_diff($pageTypes, self::MADE_AT_TYPES) !== [])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($vodPages !== null) {
            if ($vodPages === [] || !array_is_list($vodPages) || !in_array('vod', $pageTypes, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($vodPages as $page) {
                if (!is_string($page) || !in_array($page, self::VOD_PAGES, true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }
        if ($thenTypes && $categoryIds === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * ：`category_ids` 非空时，页型必须全部可按分类限定（{@see StaticPageTypes::CATEGORY_FILTERABLE_TYPES}），且不能同时给
     * `type_ids`（两种选目标方式互斥，同 `today`/`type_ids`）。
     *
     * @param array<int, mixed>|null $categoryIds
     * @param array<int, string>     $pageTypes
     * @param array<int, int>|null   $typeIds
     *
     * @return array<int, int>|null
     */
    private function assertCategoryIdsValid(?array $categoryIds, array $pageTypes, ?array $typeIds): ?array
    {
        if ($categoryIds === null) {
            return null;
        }
        if ($typeIds !== null || $categoryIds === [] || !array_is_list($categoryIds) || count($categoryIds) > self::MAX_CATEGORY_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($pageTypes as $pageType) {
            if (!in_array($pageType, StaticPageTypes::CATEGORY_FILTERABLE_TYPES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        $ids = [];
        foreach ($categoryIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * ：页型含 `label` 时 `labels` 必填（v10 `Make.php::label()` 为空报参数错误），不含时不得给；页名规则同 `Label::show()`。
     *
     * @param array<int, mixed>|null $labels
     * @param array<int, string>     $pageTypes
     *
     * @return array<int, string>|null
     */
    private function assertLabelsValid(?array $labels, array $pageTypes): ?array
    {
        $wanted = in_array(StaticPageTypes::LABEL, $pageTypes, true);
        if ($labels === null) {
            if ($wanted) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return null;
        }
        if (!$wanted || $labels === [] || !array_is_list($labels) || count($labels) > self::MAX_LABELS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($labels as $label) {
            if (!is_string($label) || preg_match(self::LABEL_PATTERN, $label) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * ：页型含 `rss` 时 `rss_variants` 可选、缺省 `["index"]`（v10 的 `rss/index`）；不含时不得给。
     *
     * @param array<int, mixed>|null $rssVariants
     * @param array<int, string>     $pageTypes
     *
     * @return array<int, string>|null
     */
    private function assertRssVariantsValid(?array $rssVariants, array $pageTypes): ?array
    {
        $wanted = in_array(StaticPageTypes::RSS, $pageTypes, true);
        if ($rssVariants === null) {
            return $wanted ? ['index'] : null;
        }
        if (!$wanted || $rssVariants === [] || !array_is_list($rssVariants)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($rssVariants as $variant) {
            if (!is_string($variant) || !in_array($variant, RssFeedService::VARIANTS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return array_values(array_unique($rssVariants));
    }

    /**
     * @param array<int, string> $pageTypes
     */
    private function assertPageTypesValid(array $pageTypes): void
    {
        if ($pageTypes === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($pageTypes as $pageType) {
            if (!StaticPageTypes::isValid($pageType)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($pageTypes) !== count(array_unique($pageTypes))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `null` 时返回 `[DEVICE_PC]`（改造前的隐含行为）；非空时要求非空
     * 列表、元素 ⊆ `DEVICES_ALL`、不重复——校验规则形状与
     * `assertPageTypesValid()` 一致，同一套先例。单字段形状（是否数组/
     * 是否字符串）已经在 `AdminStaticBuildValidate`/`PageCachePrewarmAction::
     * assertParam()` 做过，这里只做业务规则（取值域 + 去重），同
     * `page_types`/`type_ids` 的既定分工。
     *
     * @param array<int, string>|null $devices
     *
     * @return array<int, string>
     */
    private function assertDevicesValid(?array $devices): array
    {
        if ($devices === null) {
            return [self::DEVICE_PC];
        }

        if ($devices === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($devices as $device) {
            if (!in_array($device, self::DEVICES_ALL, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($devices) !== count(array_unique($devices))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $devices;
    }

    /**
     * `site_ids`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
     * 集成、预热与推送按站点扇出」，验收方决定第 5 条）：`null` 原样放行
     * （代表"全部站点"，`WarmJob` 运行时自己枚举默认站点 + 全部当前启用的
     * `site` 行，登记时不快照具体清单，与"全部站点"这个开放式范围的语义
     * 相符——不像 `devices`/`page_types` 那样有限枚举，`null` 快照成
     * "此刻全部启用的站点 id 列表"反而会让"全部"这个意图在站点增删后悄悄
     * 变成"仅这几个"，不符合站长的预期）。
     *
     * 非 `null` 时：不允许空数组；元素必须是 `0`（{@see DEFAULT_SITE_MARKER}，
     * 代表默认站点）或已存在**且启用**的 `site.id`（`SiteResolver::find()`
     * 未命中——不存在或已禁用——一律 422，同 `assertDevicesValid()`"取值域
     * 校验"同一口径）；不允许重复元素。
     *
     * @param array<int, int>|null $siteIds
     *
     * @return array<int, int>|null
     */
    private function assertSiteIdsValid(?array $siteIds): ?array
    {
        if ($siteIds === null) {
            return null;
        }

        if ($siteIds === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($siteIds as $siteId) {
            if ($siteId !== self::DEFAULT_SITE_MARKER && $this->siteResolver->find($siteId) === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (count($siteIds) !== count(array_unique($siteIds))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $siteIds;
    }

    /**
     * `total_planned` 的站点扇出倍数（阶段 18W-5）：`null`（全部站点）时
     * 用"默认站点 + 当前全部启用站点数"估算；显式清单时用清单长度。与
     * `langFanout()`/设备扇出同一类"登记时估算、跑动过程可能小于它"的
     * 既有口径——具体某个站点是否真的解析出可用域名要等 `WarmJob` 运行时
     * 才知道（同 `estimateTotal()` 类文档「必须乘上设备扇出倍数」一节）。
     *
     * @param array<int, int>|null $siteIds
     */
    private function siteFanout(?array $siteIds): int
    {
        if ($siteIds !== null) {
            return count($siteIds);
        }

        return 1 + count($this->siteResolver->allEnabledIds());
    }

    /**
     * 登记时估算 `total_planned`，纯只读 `COUNT`，不影响任务实际处理数量
     * （`WarmJob` 自己重新按 `targetIds()` 遍历，不依赖这个估算值）。
     *
     * **必须乘上语言扇出倍数**：`WarmJob::processPageType()` 对 `type` 与
     * 八个详情页型都会按 `resolveLangs()` 的结果（`warm_all_langs=true` 时
     * 是 `lang.enabled` 的全部语种，否则只有默认语言这一个）逐语言各处理
     * 一遍，`home` 同样按启用语言预热。
     * 早期版本这里没有乘这个倍数，`warm_all_langs=true` 时任务跑完的
     * `success_count + failed_count` 会稳定超过 `total_planned`，与类文档
     * "跑起来的实际数可能小于它"这句承诺矛盾——`total_planned` 存在的意义
     * 是给轮询方一个进度分母，分母本身算错比没有分母更容易误导。
     *
     * **必须乘上设备扇出倍数**（阶段 18W-3b）：`devices=["pc","wap"]` 时
     * `WarmJob::fire()` 会把每个页型都跑两遍（一遍 PC 模板、一遍手机
     * 模板），与 `langFanout()` 是同一类"跑动过程可能小于它、但不能算错"
     * 的估算——`wap` 实际是否被预热要等 `WarmJob` 运行时才知道（站点是否
     * 配置了手机模板，登记时不查这个），因此这里按"请求了就按会跑"估算，
     * 真的被跳过（`wap_skip_reason` 非空）时实际数会小于这个估算值，
     * 符合类文档「跑起来的实际数可能小于它」的既有承诺，不违反。
     *
     * @param array<int, string> $pageTypes
     * @param array<int, int>|null $typeIds
     * @param array<string, mixed> $static
     * @param array<int, string> $devices
     * @param array<int, int>|null    $categoryIds
     * @param array<int, string>|null $labels
     * @param array<int, string>|null $rssVariants
     */
    private function estimateTotal(array $pageTypes, ?array $typeIds, array $static, array $devices, bool $today = false, ?array $categoryIds = null, ?array $labels = null, ?array $rssVariants = null, bool $unmade = false, bool $thenTypes = false): int
    {
        $langFanout   = $this->langFanout();
        $deviceFanout = count($devices);
        $total        = 0;

        foreach ($pageTypes as $pageType) {
            if ($pageType === StaticPageTypes::HOME) {
                $total += $langFanout * $deviceFanout;

                continue;
            }

            // ：RSS 不分语言（`Rss` 路由没有 `:lang` 前缀），按变体数计；自定义页按页名数 × 语言计；
            // 站点地图与剧情列表是单页，同列表页型按语言计。
            if ($pageType === StaticPageTypes::RSS) {
                $total += count($rssVariants ?? []) * $deviceFanout;

                continue;
            }
            if ($pageType === StaticPageTypes::LABEL) {
                $total += count($labels ?? []) * $langFanout * $deviceFanout;

                continue;
            }
            if ($pageType === StaticPageTypes::MAP) {
                $total += $langFanout * $deviceFanout;

                continue;
            }

            // ：列表页型逐页预热，按页数（默认语言的分页）计。
            if (StaticListPageCounter::supports($pageType)) {
                $total += $this->listPageCounter->pageCount($pageType, (string) $this->configService->get('lang')['default']) * $langFanout * $deviceFanout;

                continue;
            }

            if (in_array($pageType, StaticPageTypes::LIST_TYPES, true)) {
                // 阶段 19T 新增的五个列表页型支持 `:lang` 前缀路由（同
                // 八个详情页型），`WarmJob` 按 `resolveLangs()` 逐语言遍历
                // 一次，估算必须乘上语言扇出倍数，否则 `warm_all_langs=true`
                // 时 `total_planned` 会比实际 `success_count` 小——同
                // `estimateTotal()` 类文档「必须乘上语言扇出倍数」一节
                // 对详情页型的既有要求，这里是同一类问题的第二次出现。
                $total += $langFanout * $deviceFanout;

                continue;
            }

            if ($typeIds !== null) {
                $total += count($typeIds) * $langFanout * $deviceFanout;

                continue;
            }

            if ($pageType === StaticPageTypes::TYPE) {
                $limit = (int) $static['default_limit_type'];
                $count = $today ? count($this->todayTypeIds()) : $this->targetQuery($pageType, false, $categoryIds)->count();
                $total += min($limit, $count) * $langFanout * $deviceFanout;

                continue;
            }

            // ：详情页型不截断。影片附带页（播放/下载按集）、文章第 2 页以后登记时算不出，不计入——`total_planned` 是下限。
            $total += $this->targetQuery($pageType, $today, $categoryIds, $unmade)->count() * $langFanout * $deviceFanout;
        }

        if ($thenTypes && $categoryIds !== null) {
            $total += count($categoryIds) * $langFanout * $deviceFanout;
        }

        return $total;
    }

    /**
     * `home` 以外的页型，一次要处理几种语言——与 `WarmJob::resolveLangs()`
     * 保持同一份判据，不各自维护一份可能漂移的副本。
     */
    private function langFanout(): int
    {
        if (!(bool) $this->configService->get('static')['warm_all_langs']) {
            return 1;
        }

        /** @var array<int, string> $enabled */
        $enabled = (array) $this->configService->get('lang')['enabled'];

        return max(1, count($enabled));
    }

    /**
     * `status` 对外译成字符串枚举，不直接透出库里的 tinyint——同 12D
     * `db_backup_task`/18K-A `integrity_scan`/18K-B `malware_scan` 三个
     * 既有状态机的既定输出口径（`MalwareScanService::format()`/
     * `IntegrityScanService::format()` 都这样做），契约里 `status` 字段
     * 也按这个口径写成 `enum: [queued, running, done, failed]`，不各自
     * 发明一套。
     */
    private static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_QUEUED  => 'queued',
            self::STATUS_RUNNING => 'running',
            self::STATUS_DONE    => 'done',
            self::STATUS_FAILED  => 'failed',
            default              => 'unknown',
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'status'       => self::statusLabel((int) $row['status']),
            'requested_by' => $row['requested_by'] !== null ? (int) $row['requested_by'] : null,
            'page_types'   => json_decode((string) $row['page_types'], true),
            'type_ids'     => $row['type_ids'] !== null ? json_decode((string) $row['type_ids'], true) : null,
            // ：缺列（迁移未跑）或旧行一律 null，即改动前的行为。
            'category_ids' => isset($row['category_ids']) ? json_decode((string) $row['category_ids'], true) : null,
            'labels'       => isset($row['labels']) ? json_decode((string) $row['labels'], true) : null,
            'rss_variants' => isset($row['rss_variants']) ? json_decode((string) $row['rss_variants'], true) : null,
            // 阶段 18W-3b：NULL（改造前落库的旧行，或直接绕过 registerTask()
            // 插库的测试夹具）按 [DEVICE_PC] 兜底，同类文档「设备维度」一节
            // 的既定语义。
            'devices' => $row['devices'] !== null ? json_decode((string) $row['devices'], true) : [self::DEVICE_PC],
            // 阶段 18W-5：NULL（全部站点，含改造前落库的旧行）原样透出
            // null，不伪造成一份具体清单——"全部站点"是开放式范围，见
            // assertSiteIdsValid() 类文档。
            'site_ids'      => array_key_exists('site_ids', $row) && $row['site_ids'] !== null ? json_decode((string) $row['site_ids'], true) : null,
            'force_refresh' => (bool) $row['force_refresh'],
            // ：缺列（理论上不会，迁移已跑）或旧行都按 false，即改动前的行为。
            'today' => array_key_exists('today', $row) && (bool) $row['today'],
            // ：缺列或旧行按改动前的行为（全部内容、只预热详情、不接着预热分类）。
            'unmade'          => array_key_exists('unmade', $row) && (bool) $row['unmade'],
            'vod_pages'       => isset($row['vod_pages']) ? json_decode((string) $row['vod_pages'], true) : null,
            'then_types'      => array_key_exists('then_types', $row) && (bool) $row['then_types'],
            'total_planned'   => $row['total_planned'] !== null ? (int) $row['total_planned'] : null,
            'success_count'   => (int) $row['success_count'],
            'failed_count'    => (int) $row['failed_count'],
            'wap_skip_reason' => $row['wap_skip_reason'] !== null ? (string) $row['wap_skip_reason'] : null,
            'error_message'   => $row['error_message']   !== null ? (string) $row['error_message'] : null,
            'created_at'      => $row['created_at']      !== null ? (string) $row['created_at'] : null,
            'started_at'      => $row['started_at']      !== null ? (string) $row['started_at'] : null,
            'finished_at'     => $row['finished_at']     !== null ? (string) $row['finished_at'] : null,
        ];
    }
}
