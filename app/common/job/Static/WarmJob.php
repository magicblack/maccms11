<?php

declare(strict_types=1);

namespace app\common\job\Static;

use app\common\service\ArtPublicService;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\seo\StaticListPageCounter;
use app\common\service\seo\StaticPageTypes;
use app\common\service\seo\StaticWarmTaskService;
use app\common\service\SitePresentationResolver;
use app\common\service\SiteResolver;
use app\common\service\VodPublicService;
use app\web\controller\Actor;
use app\web\controller\Art;
use app\web\controller\Down;
use app\web\controller\Index;
use app\web\controller\Label;
use app\web\controller\Live;
use app\web\controller\Manga;
use app\web\controller\Map;
use app\web\controller\Play;
use app\web\controller\Plot;
use app\web\controller\Role;
use app\web\controller\Rss;
use app\web\controller\Topic;
use app\web\controller\Type;
use app\web\controller\Vod;
use app\web\controller\VodRole;
use app\web\controller\Website;
use think\App;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 消费队列 `static.warm`（阶段 18U「静态生成」）：程序化调用 `app/web`
 * 现有控制器方法，触发 `app\common\util\PageCacheGate` 预热
 * `PageCacheService`（Valkey）。不新建任何渲染逻辑，复用控制器已经组装
 * 好的数据与既有的 `ThemeRenderer`——一次调用同时完成"数据查询 → 渲染
 * → 写缓存"三步，与真实访客命中同一份代码路径，不会出现"预热出来的
 * 内容跟真实访问看到的不一样"这类分叉。
 *
 * **只预热站点主域**（验收方决定第 3 条）：把 `$app->request->
 * domainContext` 手动设成 `DomainResolver::canonicalDomain()` 解析出的
 * 结果——控制台上下文没有真实 HTTP 请求，`DomainResolve` 中间件不会
 * 运行，本类是仓库里少数几个手动写 `domainContext` 的地方之一，同
 * `PageCacheGate` 类文档「域名缺失时直接放弃缓存」呼应：这里反过来必须
 * 主动把它填上，否则 `PageCacheGate::remember()` 会判定域名缺失、直接
 * 退化成"只渲染不缓存"，预热变成什么都没做。
 *
 * **单个目标失败不影响其余目标**：`abort(404)`（内容被下架/删除）与其它
 * 渲染期异常都在每个目标外层 `catch (Throwable)`，计入
 * `failed_count` 并继续下一个目标，不中断整个任务（同 18K-B「批中一个
 * 失败不影响其余成功」既定要求）。
 *
 * **`activeTemplatePack`（阶段 18W「多站（站群）能力」计划任务包 18W-3
 * 「请求识别与站点模板落地」）**：`PageCacheGate` 的缓存 key 现在多一个
 * "本次实际使用的模板包"分量（见该类与 `PageCacheService` 类文档），
 * 因此本类必须显式算出并写入这个值（用空 UA 字符串探测，等价于一次 PC
 * 访问），否则预热写入的 key 与真实 PC 访客的 key 不一致，预热等于白做。
 *
 * ## 设备维度（阶段 18W「多站（站群）能力」计划任务包 18W-3b，对应 v10
 * `Make.php` 的 `ac2=wap`）
 *
 * 18W-3 交付时只预热 PC 呈现，`devices` 参数不存在。已核实 v10 源码
 * （`application/admin/controller/Make.php:16`）：手机静态页生成是站长
 * 显式追加 `ac2=wap` 请求参数触发的**独立动作**，产物落到独立文件
 * （`wap_index.html` 而不是 `index.html`），不是"生成一次自动产出
 * PC/WAP 两份"——v11 没有文件产物，等价的"独立动作"落成
 * `static_warm_task.devices`：`POST /admin/page-cache/warm`/
 * `action_type=page_cache_prewarm` 的请求体新增可选 `devices` 数组
 * （`["pc"]`/`["pc","wap"]`，缺省仍是 `["pc"]`，与改造前行为零差异）。
 *
 * `devices` 含 `wap` 时，本类额外把 `pageTypes` 整体再跑一遍
 * （{@see self::resolveWapPass()}），`activeTemplatePack` 换成"手机呈现
 * 会用到的模板包"——直接复用 `SitePresentationResolver::decide()`
 * （常量 {@see self::MOBILE_PROBE_USER_AGENT} 探测，等价于一次真实手机
 * 访问），不新写一套判断逻辑，保证与 `PcWapSwitch` 中间件的判定结果
 * 完全一致（同 PC 那一遍"用空 UA 探测等价于一次 PC 访问"的既定手法）：
 *
 * - `decide()` 返回 `redirect_to !== null`（站点绑定了独立 WAP 域名）：
 *   **阶段 18W-5 起不再跳过**——直接解析这个 WAP 域名自己的
 *   `domainContext`（`bind_type=mobile`），预热它（真实手机访客会被
 *   302 过去的正是这个域名，见 {@see resolveWapPass()}）。18W-3b 交付
 *   时"预热范围只覆盖站点主域"是当时的既有限制，18W-5 起随"站点扇出"
 *   一并解除，`static_warm_task.wap_skip_reason` 不再因为这一支触发。
 * - `decide()` 返回 `is_mobile === false`（站点未配置
 *   `mob_template_dir`/`template.mobile_active`，也没有独立 WAP
 *   域名）：没有手机模板可预热，跳过并写明原因。
 * - 其余情况（同域名自适应，`is_mobile === true` 且未跳转）：
 *   `decide()['template']` 就是真实手机访客会用到的模板包，跑第二遍。
 *
 * 手机这一遍与 PC 那一遍完全独立：各自的 `pageTypes` 遍历互不影响，
 * 单个目标失败仍然只影响自己那个目标（`attempt()` 语义不变）；
 * `success_count`/`failed_count`/`total_planned` 同时覆盖两遍（`total_
 * planned` 的设备扇出倍数在 `StaticWarmTaskService::estimateTotal()`
 * 登记时就已经乘上，见该方法类文档）。
 *
 * ## 站点扇出（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
 * 集成、预热与推送按站点扇出」，验收方决定第 5 条）
 *
 * 18W-3/18W-3b 交付时本类只预热"站点主域"这**一个**目标（`domainContext`
 * 手动设成不带 `site_id` 的 `canonicalDomain()`）。18W-5 起改为按站点
 * 逐站执行：目标清单由 {@see resolveSiteTargets()} 按任务登记时快照的
 * `site_ids`（`null`=全部站点，即默认站点 + 当前全部启用的 `site` 行；
 * 非空清单=只覆盖列出的站点，`0` 代表默认站点）算出，每个目标各自解析
 * canonical 域名（`DomainResolver::canonicalDomain($siteId)`），域名解析
 * 不出来的站点（未绑定任何域名）**跳过**，不计入失败——这与"只预热站点
 * 主域"（验收方决定第 3 条）并不矛盾：那条决定管的是"同一个站点的多个
 * 别名域名只预热 canonical 这一个"，本节管的是"预热要覆盖哪些站点"，
 * 两个维度正交。全部目标都没有可用域名时任务整体失败（同改造前"站点
 * 主域未配置"的既有失败语义，见 `fire()`）。
 *
 * 每个站点目标各自独立走一遍 PC（+ 可选 WAP）两个设备维度的完整
 * `pageTypes` 遍历，`success_count`/`failed_count` 累加所有站点 ×
 * 所有设备 × 所有页型的结果；`wap_skip_reason` 在多个站点各自被跳过时
 * 拼接成一段文本（每条前缀站点标签区分，见 {@see resolveWapPass()}），
 * 不是"最后一次覆盖前面的"。
 *
 * `html_dir`（同一份验收方决定第 4 条）与模板包同源，见
 * `app\common\service\SitePresentationResolver::decide()` 与
 * `app\Request::$activeHtmlDir` 类文档，本类只是原样透传 `decide()` 的
 * 返回值，不重复判断。
 *
 * ## 照 v10 `Make.php` 的「全部」
 *
 * - 列表页型（五个 `*_index` 与 `plot_index`）逐页预热第 1..N 页（{@see StaticListPageCounter}）：第 1 页不带 `page` 查询参数（与访客
 *   打开 `/actor` 同一个缓存键），第 2 页起把请求的查询参数设成 `['page' => N]`，各页渲染完复原成空。
 * - 详情页型不截断，按 `StaticWarmTaskService::targetIdBatches()` 一批批取完；每批结束把至少一种语言渲染成功的内容回写 `made_at`
 *   （v10 `*_time_make`）。`unmade` 只取未生成/更新后未生成的。
 * - 影片附带页（`vod_pages`）：每线路每集播放页、下载页，影片角色页（有角色才预热），剧情页（`has_plot=1` 才预热）；文章接着预热第 2..N 页。
 * - `then_types`：全部页型处理完，接着预热 `category_ids` 这些分类页（v10 `jump=1`）。
 */
final class WarmJob
{
    /**
     * `page_type` => 控制器类名，8 个内容详情页型共用同一套调用形状
     * `show(int $id, string $lang = '')`（`app/web/controller/*.php` 已
     * 核实一致）。
     *
     * @var array<string, class-string>
     */
    private const DETAIL_CONTROLLERS = [
        'vod'     => Vod::class,
        'art'     => Art::class,
        'manga'   => Manga::class,
        'actor'   => Actor::class,
        'role'    => Role::class,
        'topic'   => Topic::class,
        'website' => Website::class,
        'live'    => Live::class,
    ];

    /**
     * 阶段 19「前台内容列表页」计划任务包 19T 新增：五个列表页型 =>
     * 控制器类名，`index(string $lang = '')` 形状（`app/web/controller/*.php`
     * 已核实一致，同 `DETAIL_CONTROLLERS` 既有写法）——与 `HOME` 一样是
     * "单一页面"，不按主键批量枚举目标，见 `StaticPageTypes::
     * SINGLE_TARGET_TYPES` 类文档。
     *
     * @var array<string, class-string>
     */
    private const LIST_CONTROLLERS = [
        StaticPageTypes::ACTOR_INDEX   => Actor::class,
        StaticPageTypes::ROLE_INDEX    => Role::class,
        StaticPageTypes::TOPIC_INDEX   => Topic::class,
        StaticPageTypes::WEBSITE_INDEX => Website::class,
        StaticPageTypes::LIVE_INDEX    => Live::class,
    ];

    /**
     * `SitePresentationResolver::decide()` 的手机分支判定靠
     * `MobileUserAgentDetector::isMobile()` 关键词匹配（`android`/
     * `mobile` 均命中），选它是因为它同时含两个关键词，语义上明确是"探测
     * 用的手机 UA"，不依赖任何真实设备型号字符串。
     */
    private const MOBILE_PROBE_USER_AGENT = 'cmsai-static-warm-mobile-probe (Android; Mobile)';

    public function __construct(
        private readonly App $app,
        private readonly StaticWarmTaskService $taskService,
        private readonly DomainResolver $domainResolver,
        private readonly ConfigService $configService,
        private readonly SitePresentationResolver $presentationResolver,
        private readonly SiteResolver $siteResolver,
        private readonly StaticListPageCounter $listPageCounter,
    ) {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        if (!$this->taskService->tryStart($taskId)) {
            // 已被另一次投递处理过，或任务不存在——同 12D `tryStart()` 的
            // 既定跳过语义，见 `StaticWarmTaskService::tryStart()` 类文档
            // 「已知限制」。
            $job->delete();

            return;
        }

        $task = $this->taskService->detail($taskId);

        /** @var array<int, int>|null $siteIds */
        $siteIds = $task['site_ids'];
        $targets = $this->resolveSiteTargets($siteIds);

        if ($targets === []) {
            $this->taskService->markFailed($taskId, '没有任何站点解析出可用域名（默认站点 site.url 为空或无法解析出合法 host，且请求范围内的其它站点均未绑定域名），无法确定预热产物归属的域名');
            $job->delete();

            return;
        }

        // $this->app->request 的静态类型是 think\Request（think\App 的
        // @property 注解），但 app/provider.php 已把容器绑定覆写成
        // \app\Request，运行时必然是子类，同 BaseController::__construct()
        // 的既有写法。
        /** @var \app\Request $request */
        $request                     = $this->app->request;
        $request->staticForceRefresh = (bool) $task['force_refresh'];

        /** @var array<int, string> $pageTypes */
        $pageTypes = $task['page_types'];
        /** @var array<int, int>|null $typeIds */
        $typeIds = $task['type_ids'];
        /** @var array<int, string> $devices */
        $devices = $task['devices'];
        $today   = (bool) $task['today'];
        // ：分类限定、自定义页名、RSS 变体；：未生成、影片附带页（登记时快照）。
        $targets770 = [
            'category_ids' => $task['category_ids'],
            'labels'       => $task['labels']       ?? [],
            'rss_variants' => $task['rss_variants'] ?? [],
            'unmade'       => (bool) ($task['unmade'] ?? false),
            'vod_pages'    => $task['vod_pages'] ?? [],
        ];
        // `then_types` 是「详情之后接着预热分类页」，追加成最后一个页型，复用 `type` 页型的处理（`type_ids` = 所选分类）。
        $thenTypeIds = (bool) ($task['then_types'] ?? false) && is_array($task['category_ids']) ? $task['category_ids'] : null;

        $langs          = $this->resolveLangs();
        $wapSkipReasons = [];

        foreach ($targets as $target) {
            $pcDomainContext = $this->domainResolver->resolve($target['domain']);

            // 阶段 18W-3「请求识别与站点模板落地」：空 UA 字符串恒被
            // MobileUserAgentDetector 判定为非手机，等价于一次 PC 探针
            // 请求。必须显式算出并写入 activeTemplatePack/activeHtmlDir，
            // 不能让它们保持 null——`PageCacheGate::remember()` 把 `null`
            // 当空串处理，而真实 PC 访客经过 `PcWapSwitch` 算出的值在
            // 配置了主题时不是空串；两者不一致会导致预热写入的 key 与
            // 真实访客请求的 key 对不上，预热形同虚设（缓存永远未命中）。
            $pcDecision = $this->presentationResolver->decide($pcDomainContext, '');

            // 每个设备维度对应一遍完整的 pageTypes 遍历（类文档「设备
            // 维度」，阶段 18W-3b）：`$passes` 的键只用于日志/可读性，值
            // 才是本次遍历要写入 `$request` 的域名上下文 + `decide()`
            // 结果。PC 这一遍恒用站点自己主域的 `$pcDomainContext`。
            $passes = [
                StaticWarmTaskService::DEVICE_PC => ['domainContext' => $pcDomainContext, 'decision' => $pcDecision],
            ];

            if (in_array(StaticWarmTaskService::DEVICE_WAP, $devices, true)) {
                $wapResult = $this->resolveWapPass($target, $pcDomainContext);
                if ($wapResult['pass'] !== null) {
                    $passes[StaticWarmTaskService::DEVICE_WAP] = $wapResult['pass'];
                } elseif ($wapResult['skip_reason'] !== null) {
                    $wapSkipReasons[] = $wapResult['skip_reason'];
                }
            }

            foreach ($passes as $pass) {
                // WAP 这一遍如果站点绑定了独立 WAP 域名，`domainContext`
                // 换成该 WAP 域名自己的（类文档「站点扇出」，阶段 18W-5：
                // 不再跳过，直接预热这个域名），保证 `PageCacheGate` 写入
                // 的缓存 key 与真实手机访客被 302 过去后看到的 key 一致；
                // 同域名自适应场景下与 PC 那一遍相同，仍是站点主域。
                $request->domainContext      = $pass['domainContext'];
                $request->activeTemplatePack = $pass['decision']['template'];
                $request->activeHtmlDir      = $pass['decision']['html_dir'];
                $request->activeAdsDir       = $pass['decision']['ads_dir'];

                foreach ($pageTypes as $pageType) {
                    $this->processPageType($taskId, $pageType, $typeIds, $langs, $today, $targets770);
                }
                if ($thenTypeIds !== null) {
                    $this->processPageType($taskId, StaticPageTypes::TYPE, $thenTypeIds, $langs);
                }
            }
        }

        // 多个站点各自被跳过时拼接成一段文本，不是"最后一次覆盖前面的"
        // （类文档「站点扇出」）；一条跳过原因都没有时保持 NULL（未请求
        // wap，或 wap 在全部目标站点上都确实被预热了）。
        if ($wapSkipReasons !== []) {
            $this->taskService->markWapSkipped($taskId, implode('; ', $wapSkipReasons));
        }

        $this->taskService->markDone($taskId);
        $job->delete();
    }

    /**
     * 按任务登记时快照的 `site_ids` 算出本次要预热的站点目标清单（类文档
     * 「站点扇出」）：`null`=默认站点 + 当前全部启用的 `site` 行；非空
     * 清单=只覆盖列出的站点（`0`=默认站点）。每个候选站点各自调用
     * `DomainResolver::canonicalDomain($siteId)` 解析域名，解析不出来
     * （未绑定任何域名）的候选**跳过**，不出现在返回结果里——调用方据此
     * 判断"这个站点这次没有被预热"，不算失败。
     *
     * @param array<int, int>|null $siteIds
     *
     * @return array<int, array{site_id: ?int, domain: string}>
     */
    private function resolveSiteTargets(?array $siteIds): array
    {
        $wantDefault = $siteIds === null || in_array(0, $siteIds, true);
        $wantIds     = $siteIds === null
            ? $this->siteResolver->allEnabledIds()
            : array_values(array_filter($siteIds, static fn (int $id): bool => $id !== 0));

        $targets = [];

        if ($wantDefault) {
            $domain = $this->domainResolver->canonicalDomain(null);
            if ($domain !== null) {
                $targets[] = ['site_id' => null, 'domain' => $domain];
            }
        }

        foreach ($wantIds as $id) {
            $domain = $this->domainResolver->canonicalDomain($id);
            if ($domain !== null) {
                $targets[] = ['site_id' => $id, 'domain' => $domain];
            }
        }

        return $targets;
    }

    /**
     * 判定本次任务要不要给某个站点目标跑手机呈现这一遍、跑的话用哪个
     * 域名上下文 + 呈现决策（类文档「设备维度」「站点扇出」）。
     *
     * **阶段 18W-5 变更**：18W-3b 交付时"站点绑定了独立 WAP 域名"这一支
     * 是跳过（预热范围曾经只覆盖站点主域，见 `StaticWarmTaskService`
     * 类文档「站点范围」变更前的既有限制）。18W-5 起改为**直接预热这个
     * WAP 域名**——解析出它自己的 `domainContext`（`bind_type=mobile`），
     * 用它再调一次 `decide()`：该分支不判断 UA、不跳转，恒返回手机模板，
     * 与真实手机访客被 302 过去后看到的内容/缓存 key 完全对应。
     * `wap_skip_reason` 因此几乎不会再因为"绑定了独立 WAP 域名"触发，
     * 只保留两种真正的跳过场景：站点完全没有手机呈现能力，或域名在两次
     * 查询之间被后台并发改动（防御性检查，理论上不会发生）。
     *
     * @param array{site_id: ?int, domain: string}                                                            $target
     * @param array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool} $pcDomainContext
     *
     * @return array{pass: array{domainContext: array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool}, decision: array{redirect_to: ?string, template: string, is_mobile: bool, html_dir: string, ads_dir: string}}|null, skip_reason: ?string}
     */
    private function resolveWapPass(array $target, array $pcDomainContext): array
    {
        $decision = $this->presentationResolver->decide($pcDomainContext, self::MOBILE_PROBE_USER_AGENT);
        $label    = $this->siteLabel($target);

        if ($decision['redirect_to'] !== null) {
            $wapDomain        = $decision['redirect_to'];
            $wapDomainContext = $this->domainResolver->resolve($wapDomain);
            $wapDecision      = $this->presentationResolver->decide($wapDomainContext, self::MOBILE_PROBE_USER_AGENT);

            // `bind_type=mobile` 分支恒 `redirect_to=null`、`is_mobile=true`
            // （`SitePresentationResolver::decide()` 类文档），这里仍然
            // 做防御性检查——万一两次查询之间域名绑定被并发改动，不预热
            // 一个状态不确定的目标，宁可跳过并如实说明。
            if ($wapDecision['redirect_to'] !== null || !$wapDecision['is_mobile']) {
                return [
                    'pass'        => null,
                    'skip_reason' => $label . '：绑定的 WAP 域名（' . $wapDomain . '）状态在预热期间发生变化，跳过本次手机模板预热',
                ];
            }

            return ['pass' => ['domainContext' => $wapDomainContext, 'decision' => $wapDecision], 'skip_reason' => null];
        }

        if (!$decision['is_mobile']) {
            return [
                'pass'        => null,
                'skip_reason' => $label . '：站点不用手机模板（手机端模式 site.mob_status 为关闭，或 mob_template_dir/template.mobile_active 均为空），无手机模板可预热',
            ];
        }

        return ['pass' => ['domainContext' => $pcDomainContext, 'decision' => $decision], 'skip_reason' => null];
    }

    /**
     * `wap_skip_reason` 拼接文本里用来区分是哪个站点的前缀（类文档「站点
     * 扇出」）。
     *
     * @param array{site_id: ?int, domain: string} $target
     */
    private function siteLabel(array $target): string
    {
        return $target['site_id'] === null
            ? '默认站点（' . $target['domain'] . '）'
            : '站点#' . $target['site_id'] . '（' . $target['domain'] . '）';
    }

    /**
     * @param array<int, int>|null $typeIds
     * @param array<int, string>   $langs
     * @param array{category_ids?: array<int, int>|null, labels?: array<int, string>, rss_variants?: array<int, string>, unmade?: bool, vod_pages?: array<int, string>} $targets /#836
     */
    private function processPageType(int $taskId, string $pageType, ?array $typeIds, array $langs, bool $today = false, array $targets = []): void
    {
        // ：站点地图（单页，按语言）；RSS（按变体，不分语言）；自定义页（按页名 × 语言）。
        if ($pageType === StaticPageTypes::MAP) {
            foreach ($langs as $lang) {
                $this->attempt($taskId, $pageType, null, static function (App $app) use ($lang): void {
                    $app->make(Map::class)->index($lang);
                });
            }

            return;
        }
        if ($pageType === StaticPageTypes::RSS) {
            foreach ($targets['rss_variants'] ?? [] as $variant) {
                $this->attempt($taskId, $pageType, null, static function (App $app) use ($variant): void {
                    $app->make(Rss::class)->index($variant);
                });
            }

            return;
        }
        if ($pageType === StaticPageTypes::LABEL) {
            foreach ($targets['labels'] ?? [] as $label) {
                foreach ($langs as $lang) {
                    // `/label/rank` 路由到 `Label::rank()`（排行榜数据），与 `show()` 共用缓存键 `/label/rank`——按页名走 `show()` 会把
                    // 不含排行数据的渲染结果写进排行榜页的缓存，所以与路由表同一分派。
                    $this->attempt($taskId, $pageType, null, static function (App $app) use ($label, $lang): void {
                        $controller = $app->make(Label::class);
                        $label === 'rank' ? $controller->rank($lang) : $controller->show($label, $lang);
                    });
                }
            }

            return;
        }

        if ($pageType === StaticPageTypes::HOME) {
            foreach ($langs as $lang) {
                $this->attempt($taskId, $pageType, null, static function (App $app) use ($lang): void {
                    $app->make(Index::class)->index($lang);
                });
            }

            return;
        }

        $listControllerClass = $pageType === StaticPageTypes::PLOT_INDEX ? Plot::class : (self::LIST_CONTROLLERS[$pageType] ?? null);
        if ($listControllerClass !== null) {
            // 阶段 19T 新增：没有主键概念，按语言遍历（`resolveLangs()`）； 起逐页（类文档「照 v10 `Make.php` 的『全部』」）。
            $defaultLang = (string) $this->configService->get('lang')['default'];
            foreach ($langs as $lang) {
                $pages = $this->listPageCounter->pageCount($pageType, $lang === '' ? $defaultLang : $lang);
                for ($page = 1; $page <= $pages; $page++) {
                    $this->attempt($taskId, $pageType, null, function (App $app) use ($listControllerClass, $lang, $page): void {
                        /** @var Actor|Role|Topic|Website|Live|Plot $controller */
                        $controller = $app->make($listControllerClass);
                        $this->withQuery($page > 1 ? ['page' => $page] : [], static fn () => $controller->index($lang));
                    });
                }
            }

            return;
        }

        if ($pageType === StaticPageTypes::TYPE) {
            $ids   = $this->taskService->targetIds($pageType, $typeIds, $today, $targets['category_ids'] ?? null);
            $enMap = $this->taskService->typeEnByIds(array_values(array_filter($ids, static fn (mixed $v): bool => $v !== null)));
            foreach ($enMap as $id => $en) {
                foreach ($langs as $lang) {
                    $this->attempt($taskId, $pageType, $id, static function (App $app) use ($en, $lang): void {
                        $app->make(Type::class)->show($en, $lang);
                    });
                }
            }

            return;
        }

        $controllerClass = $pageType === StaticPageTypes::PLOT ? Plot::class : (self::DETAIL_CONTROLLERS[$pageType] ?? null);
        if ($controllerClass === null) {
            return;
        }

        /** @var array<int, string> $vodPages */
        $vodPages = $pageType === 'vod' ? ($targets['vod_pages'] ?? []) : [];

        foreach ($this->taskService->targetIdBatches($pageType, $typeIds, $today, $targets['category_ids'] ?? null, $targets['unmade'] ?? false) as $batch) {
            $made = [];
            foreach ($batch as $id) {
                foreach ($langs as $lang) {
                    $ok = $this->attempt($taskId, $pageType, $id, static function (App $app) use ($controllerClass, $id, $lang): void {
                        /** @var Vod|Art|Manga|Actor|Role|Topic|Website|Live|Plot $controller */
                        $controller = $app->make($controllerClass);
                        $controller->show($id, $lang);
                    });
                    if ($ok) {
                        $made[$id] = $id;
                    }
                    if ($pageType === 'art') {
                        $this->warmArtPages($taskId, $id, $lang);
                    }
                    if ($vodPages !== []) {
                        $this->warmVodPages($taskId, $id, $lang, $vodPages);
                    }
                }
            }
            $this->taskService->markMade($pageType, array_values($made));
        }
    }

    /**
     * 文章第 2..N 页阅读页。
     */
    private function warmArtPages(int $taskId, int $id, string $lang): void
    {
        $pages = $this->app->make(ArtPublicService::class)->pageCount($id, $this->activeLang($lang));
        for ($page = 2; $page <= $pages; $page++) {
            $this->attempt($taskId, 'art', $id, static function (App $app) use ($id, $page, $lang): void {
                $app->make(Art::class)->page($id, $page, $lang);
            });
        }
    }

    /**
     * 影片附带页、角色页、剧情页）。角色页只在影片有启用角色时、
     * 剧情页只在 `has_plot=1` 时预热（v10 同样先判 `role` 行数、`vod_plot_total`）。
     *
     * @param array<int, string> $vodPages
     */
    private function warmVodPages(int $taskId, int $id, string $lang, array $vodPages): void
    {
        $vodPublic  = $this->app->make(VodPublicService::class);
        $activeLang = $this->activeLang($lang);
        foreach (['play' => Play::class, 'down' => Down::class] as $dimension => $class) {
            if (!in_array($dimension, $vodPages, true)) {
                continue;
            }
            foreach ($vodPublic->episodeCoordinates($id, $dimension, $activeLang) as [$sid, $nid]) {
                $this->attempt($taskId, 'vod_' . $dimension, $id, static function (App $app) use ($class, $id, $sid, $nid, $lang): void {
                    /** @var Play|Down $controller */
                    $controller = $app->make($class);
                    $controller->show($id, $sid, $nid, $lang);
                });
            }
        }
        if (in_array('role', $vodPages, true) && Db::name('role')->where('vod_id', $id)->where('status', 1)->whereNull('recycled_at')->count() > 0) {
            $this->attempt($taskId, 'vod_role', $id, static function (App $app) use ($id, $lang): void {
                $app->make(VodRole::class)->show($id, $lang);
            });
        }
        if (in_array('plot', $vodPages, true) && (int) Db::name('vod')->where('id', $id)->value('has_plot') === 1) {
            $this->attempt($taskId, 'vod_plot', $id, static function (App $app) use ($id, $lang): void {
                $app->make(Plot::class)->show($id, $lang);
            });
        }
    }

    /** `resolveLangs()` 的 `''`（默认语言不带前缀）换成实际语言码，给按语言取数据的服务用。 */
    private function activeLang(string $lang): string
    {
        return $lang === '' ? (string) $this->configService->get('lang')['default'] : $lang;
    }

    /**
     * 在给定查询参数下渲染（列表分页），结束后复原成空——控制台上下文的请求本来没有查询参数，其余页型都按空查询渲染。
     *
     * @param array<string, mixed> $query
     */
    private function withQuery(array $query, callable $render): void
    {
        $this->app->request->withGet($query);
        try {
            $render();
        } finally {
            $this->app->request->withGet([]);
        }
    }

    /**
     * @param callable(App): void $render
     */
    private function attempt(int $taskId, string $pageType, ?int $targetId, callable $render): bool
    {
        try {
            $render($this->app);
            $this->taskService->incrementSuccess($taskId);

            return true;
        } catch (Throwable $e) {
            $this->taskService->incrementFailed($taskId);
            Log::record(sprintf(
                'static.warm task_id=%d page_type=%s target_id=%s 预热失败：%s',
                $taskId,
                $pageType,
                $targetId !== null ? (string) $targetId : 'null',
                $e->getMessage(),
            ), 'warning');

            return false;
        }
    }

    /**
     * `config.static.warm_all_langs`（默认 `false`，验收方决定第 5 条）为
     * `true` 时返回全部启用语言，`lang.default` 对应传给控制器的参数是
     * `''`（默认语言不带 URL 前缀，见各控制器 `resolveLang('')` 的既定
     * 语义），其余语言传实际语言码。
     *
     * @return array<int, string>
     */
    private function resolveLangs(): array
    {
        $lang        = $this->configService->get('lang');
        $defaultLang = (string) $lang['default'];

        if (!(bool) $this->configService->get('static')['warm_all_langs']) {
            return [''];
        }

        /** @var array<int, string> $enabled */
        $enabled = (array) $lang['enabled'];

        return array_map(static fn (string $l): string => $l === $defaultLang ? '' : $l, $enabled);
    }
}
