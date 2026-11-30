<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Seo\BatchPageJob;
use app\common\job\Seo\PushJob;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\CredentialMask;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;
use app\common\service\SiteResolver;
use app\common\service\TypeVisibilityService;
use app\common\service\UrlRuleService;
use app\common\util\FormatCharGuard;
use app\common\util\InstallDir;
use think\facade\Db;
use think\facade\Queue;

/**
 * SEO 推送（阶段 13「系统设置与外部整合」计划任务包 13E，v11 取舍 9）：
 * 登记任务、每日配额、真正的出站推送（供 `app\common\job\Seo\PushJob`
 * 调用）全部收在这里——照抄 `app\common\service\sms\SmsService` 的既定
 * 分工，控制器只调用本类的公开方法，不直接碰 `seo_push_task` 表。
 *
 * **目标端点白名单是代码常量**（`SeoEndpointRegistry`），请求方只能选
 * `endpoint` 代码，选不到目标 URL 本身；**每日配额**用 `seo_push_task`
 * 当天（服务器本地日历日）的行数现查现算，配额耗尽 `register()` 抛
 * `too_many_requests`（429），不入队。
 *
 * ## 配额维度（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
 * 集成、推送与预热按站点扇出」）
 *
 * v10 `application/admin/controller/Urlsend.php` 核实：推送页从未有过
 * "每日配额"这个概念（`config['site']['site_url']` 是唯一的目标，也从
 * 没有"多个域名各自的配额"这回事），因此**没有 v10 先例**可以照抄。
 * 本包新增站点扇出后，选择**按域名计**——`A` 站点当天推送耗尽配额不
 * 影响 `B` 站点当天仍能推送，理由：
 *
 * 1. 多站场景下每个站点是独立的 SEO 主体（各自的 canonical 域名、各自
 *    向搜索引擎证明自己的收录），共用一个全局配额桶意味着"站点数越多，
 *    每个站点实际能用到的配额越少"，这与"按站点扇出"这个功能本身的
 *    诉求（让每个站点都能被搜索引擎发现）相悖；
 * 2. `register()`（单条登记）接受管理员任意提供的 `url`，域名本来就
 *    可能不是本站任何一个已登记站点——按域名计对这类"随手推一条别的
 *    页面"的用法同样成立（不会因为推了很多条 `a.example` 的 URL 而
 *    影响推 `b.example` 的额度），比全局共享一个数字更符合直觉。
 *
 * 落地：`seo_push_task` 新增 `domain` 列（迁移
 * `20260924001902_add_domain_to_seo_push_task_table`），`register()`
 * 用 `parse_url($url, PHP_URL_HOST)` 的归一化结果，`registerBatch()`
 * 用该次扇出目标站点的 canonical 域名；`seo_push_quota_lock` 的
 * "一天一行"锁粒度不变，只是 {@see lockQuotaAndCountToday()} 的
 * `COUNT` 查询新增 `domain` 过滤条件——锁本身只负责把同一天的并发登记
 * 请求整体串行化，不需要跟着拆成"一天一域名一行"也能保证正确性，改动
 * 面因此更小。`GET /admin/seo-push` 的 `quota` 字段维持**全局聚合**
 * （不按域名过滤，见 `quotaUsage()`），只是后台列表页的只读展示，不
 * 参与任何准入判断——真正决定"这次能不能推"的准入逻辑（`register()`/
 * `registerBatch()`）才是按域名计。
 */
final class SeoPushService
{
    /** ：install_dir（拼对外绝对地址时加在路径前；读一次缓存）。 */
    private ?string $installDir = null;

    /** `seo_push_task.status`。 */
    public const STATUS_QUEUED = 0;
    public const STATUS_DONE   = 1;
    public const STATUS_FAILED = 2;

    private const CONNECT_TIMEOUT = 5.0;
    private const TOTAL_TIMEOUT   = 10.0;

    private const ALLOWED_CREATE_KEYS = ['endpoint', 'url'];
    private const ALLOWED_LIST_KEYS   = ['page', 'per_page', 'status', 'endpoint'];
    private const ALLOWED_BATCH_KEYS  = ['endpoint', 'module', 'scope', 'limit', 'page', 'ids', 'all_pages'];

    /**
     * 批量推送的范围：`today` 按更新时间、`today_added` 按添加时间（v10 `Urlsend::data()` 的 `range=1` → `time_add`）、`all` 不限。
     *
     * @var array<int, string>
     */
    public const BATCH_SCOPES = ['today', 'today_added', 'all'];

    /** `ids` 单次上限，同 `BATCH_MAX_LIMIT` 量级。 */
    private const BATCH_MAX_IDS = 1000;

    private const URL_MAX_LENGTH = 500;

    /**
     * `POST /admin/seo-push/batch` 支持的模块（阶段 18「部署编排」计划
     * 任务包 18S，前端缺口 #15）：v10 推送页（`application/admin/
     * controller/Urlsend.php`）实际支持的 7 个模块，v11 表名与模块名
     * 恰好一致。`live` 不在其中——v10 推送页从未支持它。
     *
     * **路径改走 `UrlRuleService::build()`（阶段 19「伪静态路由引擎」设计
     * 批次四， §6）**：
     * 14E 交付时 `url_rule.*` 尚未接入任何路由，本类当时与
     * `SitemapBuildService::collectUrls()`/`StaticBuildService` 一样选择
     * 直接拼当前真实路由的路径形状（`/vod/' . $id` 等）——那个判断在
     * "url_rule 从未生效"这个前提下是对的。阶段 19 批次三把 `url_rule`
     * 接入了兜底路由（`app\web\controller\UrlRuleDispatch`），批次四起
     * `url_rule` 生成的地址**真实可达**，本类因此改为调用
     * `UrlRuleService::build($module, [...])`——推给 Baidu/Bing 的地址
     * 现在跟随站长在 `url_rule` 里配置的规则（含 `id_mode`），不再固定为
     * 原生路由形状。**默认配置下这是一处刻意的行为变化，不是"逐字节
     * 一致"**：`url_rule.<module>` 出厂默认模板本身带 `.html` 后缀
     * （`ConfigService::SCOPES['url_rule']`），默认配置下推送的地址会从
     * `https://d/vod/123` 变成 `https://d/vod/123.html`——这正是本批要
     * 交付的能力（让 SEO 推送地址可配置），旧的
     * `tests/Feature/Seo/AdminSeoPushBatchHttpTest.php`「不经 url_rule
     * 模板」用例已相应改写为断言新形状 + 一条"改规则后地址跟着变"的用例，
     * 见该文件。`StaticBuildService`（14D，命令式的可选静态产物）不在本批
     * 范围内，按现状保留（该类类文档"路径形状"一节维持原样，其消费的
     * `SeoMetaService::parseRoute()` 已升级识别 `url_rule` 形状，不影响
     * `StaticBuildService` 自身仍产出原生路径这一既有选择）。7 个模块与
     * `UrlRuleService::TYPES` 对应：`vod`、`art`、`manga`、`actor`、
     * `role`、`topic`、`website`（`live` 不在本类 `BATCH_MODULES` 内，
     * 与 v10 推送页既有范围一致）。
     *
     * 阶段 19「自定义定时任务」把本常量从 `private` 改为 `public`——
     * `app\common\service\schedule\action\SeoPushBatchAction::assertParam()`
     * 需要在真正调用 `registerBatch()` 之前（CRUD 保存时）就校验 `module`
     * 取值合法，不能等到执行阶段才失败；直接引用这份唯一权威清单，不在
     * 别处复制一份容易漂移的白名单。
     *
     * @var array<int, string>
     */
    public const BATCH_MODULES = ['vod', 'art', 'topic', 'actor', 'role', 'manga', 'website'];

    private const BATCH_DEFAULT_LIMIT = 100;
    private const BATCH_MAX_LIMIT     = 2000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $safeHttpClient,
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly UrlRuleService $urlRuleService,
        private readonly TypeVisibilityService $typeVisibility,
        private readonly SeoPushTransportInterface $transport = new CurlSeoPushTransport(),
    ) {
    }

    /**
     * 登记一次推送任务：校验 `endpoint`/`url` 形状 → 配额检查 → 入队
     * `seo.push`。
     *
     * 配额锁 + 计数与 `registerBatch()` 共用同一个方法，教训与死锁分析
     * 只写在那一处，见 {@see lockQuotaAndCountToday()}。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed（未知字段/`endpoint` 未登记/`url` 形状不合法）、
     *                       too_many_requests（当天配额已用尽，429）
     */
    public function register(array $data, ?int $adminId): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_CREATE_KEYS);

        $endpoint = (string) ($data['endpoint'] ?? '');
        if (!SeoEndpointRegistry::isRegistered($endpoint)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $url = trim((string) ($data['url'] ?? ''));
        $this->assertValidPushUrl($url);

        // 配额按域名计（类文档「配额维度」，阶段 18W-5）：`url` 是管理员
        // 任意提供的绝对地址，域名归一化只做小写化（同 `DomainNormalizer`
        // 的 host 归一化口径），解析不出合法 host 时落在同一个空串桶。
        $domain = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        $quota = (int) $this->configService->get('seo')['daily_quota'];

        $taskId = Db::transaction(function () use ($endpoint, $url, $domain, $adminId, $quota): int {
            $usedToday = $this->lockQuotaAndCountToday($domain);

            if ($usedToday >= $quota) {
                [, $tomorrowStart] = self::todayRange();
                $retryAfter        = strtotime($tomorrowStart) - time();
                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
            }

            $now = date('Y-m-d H:i:s');

            return (int) Db::name('seo_push_task')->insertGetId([
                'endpoint'   => $endpoint,
                'url'        => $url,
                'domain'     => $domain,
                'status'     => self::STATUS_QUEUED,
                'admin_id'   => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        Queue::push(PushJob::class, ['task_id' => $taskId], 'seo.push');

        return $this->detail($taskId);
    }

    /**
     * `POST /admin/seo-push/batch`（阶段 18「部署编排」计划任务包 18S，
     * 前端缺口 #15；阶段 18W「多站（站群）能力」计划任务包 18W-5「多站
     * SEO 集成、预热与推送按站点扇出」改为按站点扇出）：按模块枚举已
     * 发布、未回收的内容，对每个站点（默认站点 + 全部启用中的 `site`
     * 行，见 {@see resolvePushTargets()}）各自用该站点的 canonical 域名
     * 批量登记推送任务，按 `seo.daily_quota` 截断——**配额用完后剩余的
     * 计入 `skipped`，不报错、不抛 429**（与单条登记端点 `register()` 的
     * "配额耗尽即 429" 语义刻意不同：批量场景下站长期望的是"能推多少推
     * 多少"，不是"整批失败"）。**配额按域名计**（类文档「配额维度」，
     * 18W-5）：某个站点配额耗尽只影响它自己，不影响其它站点。
     *
     * 枚举范围：`status = 1`（已发布/已审）且 `recycled_at IS NULL`
     * （未回收），7 个内容表定义一致（迁移
     * `20260910000004/5/6/7`、`20260912000001/2`）——枚举本身**不按站点
     * 分页**，`limit`/`page` 对所有站点是同一批内容 id，只是各站点各自
     * 拼出自己域名下的 URL、各自按自己的配额截断。`scope=today` 按
     * `updated_at` 落在 `[今天 00:00:00, 明天 00:00:00)`（服务器本地
     * 时区，同 `todayRange()`——`config.site` 目前没有独立的时区键，
     * 全仓库"今天"的口径统一来自 PHP 进程时区，与单条登记端点的配额
     * 窗口是同一套时区口径，不是另开一套）。`scope=today_added` 按
     * `created_at` 取今天。
     * `ids`只推这些 id，与 `scope` 同时成立（v10 `ids` 与 `ac2=today` 同时生效）。
     *
     * 并发防超发与 `register()` 共用同一套锁（`seo_push_quota_lock`
     * 行锁 + `seo_push_task` 当天行数 `lock(true)` 计数，见
     * {@see lockQuotaAndCountToday()}），只是把"判断一次、插入一行"
     * 扩展成"对每个站点各判断一次、各插入 0~N 行"，同一个事务内完成，
     * 不会与并发的单条/批量登记产生竞态。
     *
     * 生成出来的每条 URL 与单条登记端点 `register()` 同一口径，都要过
     * `assertValidPushUrl()`——校验不通过的计入 `skipped`，不中断整批、
     * 也不占配额（不增加 `$accepted`，不进入配额耗尽判断）。当前实现下
     * `$domain`/`$module`/`(int) $row['id']` 均来自受信任、已归一化的
     * 来源（`DomainResolver::canonicalDomain()` 返回值经
     * `DomainNormalizer` 归一化只含 `[a-z0-9-.]`、`$module` 取自代码常量
     * 白名单、`$scheme` 只能是 `http`/`https`），正常运营下这条校验永远
     * 不会失败——保留它是为了与 `register()` 同一口径，防止将来这三个
     * 来源中的任何一个不再天然安全时失去这道防线。
     *
     * @param array<string, mixed>                                   $data
     * @param (callable(string, string, string, int): string)|null $urlBuilder 仅供测试使用：
     *        替换默认的 URL 拼接规则（`{scheme}://{domain}` + `UrlRuleService::
     *        build($module, ['id' => $id, 'en' => ...])` 生成的路径，阶段 19
     *        批次四起），用于构造一个会被 `assertValidPushUrl()` 拒绝的 URL——
     *        三个真实来源（`DomainResolver`/模块白名单/内容表主键）在正常
     *        配置下永远产出合法 URL（见上），无法在不改动生产代码校验规则的
     *        前提下自然触发校验失败，故照抄 `DataReplaceTaskService::execute()`
     *        的 `$afterChunkHook` 既定手法开一个测试专用接缝。生产路径永远
     *        传 `null`（控制器从不传第三个参数），不影响行为。多站点扇出下
     *        每个站点各自调用一次这个闭包。
     *
     * @return array{accepted: int, skipped: int, quota_left: int, sites: array<int, array{site_id: ?int, domain: string, accepted: int, skipped: int, quota_left: int}>, next_page: ?int}
     *         `next_page`：`all_pages=true` 且已把下一页投进队列时为其页码，否则 `null`。
     *         `accepted`/`skipped` 是全部站点的合计；`quota_left` 是
     *         `sites[0]` 的值（零配置场景下只有默认站点一个目标，与本字段
     *         新增前逐字节一致；真实多站场景下代表默认站点自己的剩余配额，
     *         需要看其它站点的用量请读 `sites`）；`sites` 每个元素对应一个
     *         实际扇出到的站点（未绑定任何域名的站点不出现在这里，同
     *         `WarmJob` 的站点扇出既定处置——不是失败，只是这次没有可用
     *         目标）。
     *
     * @throws ApiException validation_failed（未知字段/`endpoint` 未登记/`module` 不支持/
     *                       `scope` 非法/`limit`、`page` 越界）；没有任何站点解析出
     *                       可用域名（含零配置下默认站点主域未配置/协议不可信）时同样
     *                       422 `validation_failed`
     */
    public function registerBatch(array $data, ?int $adminId, mixed $urlBuilder = null): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_BATCH_KEYS);

        $endpoint = (string) ($data['endpoint'] ?? '');
        if (!SeoEndpointRegistry::isRegistered($endpoint)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $module = (string) ($data['module'] ?? '');
        if (!in_array($module, self::BATCH_MODULES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $scope = (string) ($data['scope'] ?? 'all');
        if (!in_array($scope, self::BATCH_SCOPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = null;
        if (array_key_exists('ids', $data)) {
            $ids = $data['ids'];
            if (!is_array($ids) || $ids === [] || !array_is_list($ids) || count($ids) > self::BATCH_MAX_IDS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        // ：v10 推送页推完一页自动跳下一页；这里只登记本页，满页时把下一页投进队列接力（见方法末尾）。
        $allPages = array_key_exists('all_pages', $data) ? $data['all_pages'] : false;
        if (!is_bool($allPages)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page  = array_key_exists('page', $data) ? (int) $data['page'] : 1;
        $limit = array_key_exists('limit', $data) ? (int) $data['limit'] : self::BATCH_DEFAULT_LIMIT;
        if ($page < 1 || $limit < 1 || $limit > self::BATCH_MAX_LIMIT) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $targets = $this->resolvePushTargets();
        if ($targets === []) {
            // 没有任何站点解析出可用域名（零配置下即"默认站点主域未配置
            // 或协议不可信"，与本字段新增前的既有 422 语义完全一致）。
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var \think\db\Query $rowsQuery */
        $rowsQuery = Db::name($module)->where('status', 1)->whereNull('recycled_at');
        // ：禁用分类（含父分类禁用的子分类）下的内容不推送（同 #1700）。
        $this->typeVisibility->excludeDisabledFor($module, $rowsQuery);
        if ($scope === 'today' || $scope === 'today_added') {
            [$todayStart, $tomorrowStart] = self::todayRange();
            $column                       = $scope === 'today' ? 'updated_at' : 'created_at';
            $rowsQuery->where($column, '>=', $todayStart)->where($column, '<', $tomorrowStart);
        }
        if ($ids !== null) {
            $rowsQuery->whereIn('id', $ids);
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $rowsQuery->order('id', 'asc')->page($page, $limit)->field(['id', 'en'])->select()->toArray();

        if ($rows === []) {
            $quota = (int) $this->configService->get('seo')['daily_quota'];
            $sites = array_map(
                fn (array $target): array => [
                    'site_id'    => $target['site_id'],
                    'domain'     => $target['domain'],
                    'accepted'   => 0,
                    'skipped'    => 0,
                    'quota_left' => $this->domainQuotaLeftUnlocked($target['domain'], $quota),
                ],
                $targets,
            );

            return ['accepted' => 0, 'skipped' => 0, 'quota_left' => $sites[0]['quota_left'], 'sites' => $sites, 'next_page' => null];
        }

        [$accepted, $skipped, $taskIds, $sites] = Db::transaction(function () use ($rows, $module, $endpoint, $adminId, $targets, $urlBuilder): array {
            $quota = (int) $this->configService->get('seo')['daily_quota'];

            $accepted = 0;
            $skipped  = 0;
            $taskIds  = [];
            $sites    = [];
            $now      = date('Y-m-d H:i:s');

            foreach ($targets as $target) {
                $domain = $target['domain'];
                $scheme = $target['scheme'];

                // 配额锁 + 计数同 `register()`，见
                // `lockQuotaAndCountToday()` 方法文档——两处共用同一把
                // 锁、同一段"为什么要 lock(true)"的教训，只在那一处保留；
                // 每个站点各自算自己域名下的用量，互不影响。
                $usedToday    = $this->lockQuotaAndCountToday($domain);
                $siteAccepted = 0;
                $siteSkipped  = 0;

                foreach ($rows as $row) {
                    if ($usedToday + $siteAccepted >= $quota) {
                        $siteSkipped++;

                        continue;
                    }

                    $id = (int) $row['id'];
                    if (is_callable($urlBuilder)) {
                        $url = (string) $urlBuilder($scheme, $domain, $module, $id);
                    } else {
                        $rawAlias = isset($row['en']) && is_string($row['en']) ? $row['en'] : null;
                        $path     = $this->urlRuleService->build($module, [
                            'id' => $id,
                            'en' => $this->urlRuleService->resolveAlias($module, $id, $rawAlias),
                        ]);
                        $url = $scheme . '://' . $this->domainResolver->authorityFor($domain) . $this->withInstallDir($path);
                    }

                    // 与 `register()` 同一口径的校验；不通过的计入
                    // `skipped`，不中断整批、不占配额（不走到下面的
                    // insert/`$siteAccepted++`）。
                    try {
                        $this->assertValidPushUrl($url);
                    } catch (ApiException) {
                        $siteSkipped++;

                        continue;
                    }

                    $taskIds[] = (int) Db::name('seo_push_task')->insertGetId([
                        'endpoint'   => $endpoint,
                        'url'        => $url,
                        'domain'     => $domain,
                        'status'     => self::STATUS_QUEUED,
                        'admin_id'   => $adminId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $siteAccepted++;
                }

                $accepted += $siteAccepted;
                $skipped  += $siteSkipped;
                $sites[] = [
                    'site_id'    => $target['site_id'],
                    'domain'     => $domain,
                    'accepted'   => $siteAccepted,
                    'skipped'    => $siteSkipped,
                    'quota_left' => max(0, $quota - $usedToday - $siteAccepted),
                ];
            }

            return [$accepted, $skipped, $taskIds, $sites];
        });

        foreach ($taskIds as $taskId) {
            Queue::push(PushJob::class, ['task_id' => $taskId], 'seo.push');
        }

        // ：满页才可能还有下一页；全部站点配额都已用尽时后面的页只会全部 skipped，不再接力。
        $nextPage  = null;
        $quotaLeft = array_sum(array_column($sites, 'quota_left'));
        if ($allPages && count($rows) === $limit && $quotaLeft > 0) {
            $nextPage = $page + 1;
            $next     = ['endpoint' => $endpoint, 'module' => $module, 'scope' => $scope, 'limit' => $limit, 'page' => $nextPage, 'all_pages' => true];
            if ($ids !== null) {
                $next['ids'] = $ids;
            }
            Queue::push(BatchPageJob::class, ['batch' => $next, 'admin_id' => $adminId], 'seo.push');
        }

        return ['accepted' => $accepted, 'skipped' => $skipped, 'quota_left' => $sites[0]['quota_left'], 'sites' => $sites, 'next_page' => $nextPage];
    }

    /**
     * `registerBatch()` 的站点扇出目标清单（阶段 18W-5，验收方决定第 5
     * 条）：默认站点（`DomainResolver::canonicalDomain(null)`/
     * `canonicalScheme()`，与本方法改造前逐字节一致的解析方式）+ 全部
     * 当前启用中的 `site` 行（`DomainResolver::canonicalDomain($id)`，
     * 协议用 `bestEffortScheme()`——具体站点没有独立的 `site.url`/协议
     * 配置可交叉核对，`canonicalScheme()` 那套"两个数据源矛盾就不生成"
     * 判断不适用，同 `SeoMetaService`/`SitePresentationResolver` 对
     * "没有第二个信息源"场景的既定处理）。未绑定任何域名的站点不出现在
     * 返回结果里（跳过，不是失败）。
     *
     * @return array<int, array{site_id: ?int, domain: string, scheme: string}>
     */
    private function resolvePushTargets(): array
    {
        $targets = [];

        $defaultDomain = $this->domainResolver->canonicalDomain(null);
        $defaultScheme = $defaultDomain !== null ? $this->domainResolver->canonicalScheme() : null;
        if ($defaultDomain !== null && $defaultScheme !== null) {
            $targets[] = ['site_id' => null, 'domain' => $defaultDomain, 'scheme' => $defaultScheme];
        }

        foreach ($this->siteResolver->allEnabledIds() as $id) {
            $domain = $this->domainResolver->canonicalDomain($id);
            if ($domain !== null) {
                $targets[] = ['site_id' => $id, 'domain' => $domain, 'scheme' => $this->domainResolver->bestEffortScheme()];
            }
        }

        return $targets;
    }

    /**
     * `registerBatch()` 枚举结果为空（没有内容可推）时展示用的剩余配额
     * ——不需要事务/行锁（这条路径不会写任何行），普通计数即可，同
     * `quotaUsage()`（全局聚合版本）的既定"只读展示不需要锁"口径，只是
     * 这里按 `domain` 过滤。
     */
    private function domainQuotaLeftUnlocked(string $domain, int $quota): int
    {
        [$todayStart, $tomorrowStart] = self::todayRange();
        $usedToday                    = (int) Db::name('seo_push_task')
            ->where('created_at', '>=', $todayStart)
            ->where('created_at', '<', $tomorrowStart)
            ->where('domain', $domain)
            ->count();

        return max(0, $quota - $usedToday);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function detail(int $taskId): array
    {
        $row = $this->findRaw($taskId);
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * `app\common\job\Seo\PushJob` 专用：不存在时返回 null，不抛 404
     * （后台任务没有"面向请求方"的语义）。
     *
     * @return array<string, mixed>|null
     */
    public function findRaw(int $taskId): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('seo_push_task')->where('id', $taskId)->find();

        return $row;
    }

    /**
     * `GET /admin/seo-push`：历史分页 + 当天配额用量。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, quota: array<string, mixed>}
     *
     * @throws ApiException validation_failed（未知查询键/`status`、`endpoint` 取值非法）
     */
    public function list(array $query, int $page, int $perPage): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_LIST_KEYS);

        /** @var \think\db\Query $builder */
        $builder = Db::name('seo_push_task');

        if (array_key_exists('status', $query)) {
            $builder->where('status', self::statusToInt((string) $query['status']));
        }

        if (array_key_exists('endpoint', $query)) {
            $endpoint = (string) $query['endpoint'];
            if (!SeoEndpointRegistry::isRegistered($endpoint)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $builder->where('endpoint', $endpoint);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(self::format(...), $rows),
            'total' => $total,
            'quota' => $this->quotaUsage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quotaUsage(): array
    {
        $quota = (int) $this->configService->get('seo')['daily_quota'];

        [$todayStart, $tomorrowStart] = self::todayRange();
        $usedToday                    = Db::name('seo_push_task')
            ->where('created_at', '>=', $todayStart)
            ->where('created_at', '<', $tomorrowStart)
            ->count();

        return [
            'daily_quota' => $quota,
            'used_today'  => $usedToday,
            'remaining'   => max(0, $quota - $usedToday),
        ];
    }

    /**
     * `app\common\job\Seo\PushJob` 专用：真正发起出站推送。成功即把状态
     * 置 `done`，失败按 `NetworkException`/`BlockedUrlException`/
     * `SeoPushResponseInvalidException` 分类抛出，由调用方（`PushJob`）
     * 决定重试或立即失败。
     *
     * @throws BlockedUrlException
     * @throws NetworkException
     * @throws SeoPushResponseInvalidException
     */
    public function deliver(int $taskId, string $endpoint, string $url): void
    {
        $cfg = $this->configService->get('seo');

        $responseStatus = match ($endpoint) {
            SeoEndpointRegistry::BAIDU     => $this->pushBaidu($url, $cfg, SeoEndpointRegistry::BAIDU, 'baidu_token'),
            SeoEndpointRegistry::BAIDUFAST => $this->pushBaidu($url, $cfg, SeoEndpointRegistry::BAIDUFAST, 'baidufast_token'),
            SeoEndpointRegistry::BING      => $this->pushBing($url, $cfg),
            default                        => throw new ApiException(ErrorCode::ValidationFailed),
        };

        Db::name('seo_push_task')->where('id', $taskId)->update([
            'status'          => self::STATUS_DONE,
            'response_status' => $responseStatus,
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param string $code   稳定的失败原因码：`NetworkErrorKind` 的值
     *                       （timeout/client_error/server_error/connection_failed）、`blocked`，或
     *                       `SeoPushResponseInvalidException::REASON_*`
     * @param string $reason 诊断串（`error_message` 列），给排障看，界面不直接展示
     */
    public function markFailed(int $taskId, string $code, string $reason): void
    {
        Db::name('seo_push_task')->where('id', $taskId)->update([
            'status'        => self::STATUS_FAILED,
            'error_code'    => $code,
            'error_message' => mb_substr($this->redactDiagnostic($reason), 0, 500),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * ：推送诊断串（日志、`error_message`）写出前的脱敏。百度 token 按协议走查询串
     * （`?site=…&token=…`），网络异常的消息会带上完整地址；照 v10 `urlsend/Baidu.php` 的
     * `token=***` 掩码。两层：查询串里的密钥类参数按 `CredentialMask` 换成 `***`；
     * 再把 `config.seo` 里配置的凭据原文及其 URL 编码形式逐个替换，覆盖不以查询串形式出现的情况。
     */
    public function redactDiagnostic(string $text): string
    {
        $text = self::redactQueryCredentials($text);

        $cfg = $this->configService->get('seo');
        foreach (['baidu_token', 'baidufast_token', 'bing_key'] as $key) {
            $secret = trim((string) ($cfg[$key] ?? ''));
            if ($secret === '') {
                continue;
            }
            $text = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '***', $text);
        }

        return $text;
    }

    /**
     * 查询串凭据掩码（不读配置，`format()` 输出时兜底用，见 ；规则见 `CredentialMask`）。
     */
    public static function redactQueryCredentials(string $text): string
    {
        return CredentialMask::mask($text);
    }

    /**
     * 百度搜索资源平台「实时推送」：`POST {endpoint}?site=&token=`，
     * 请求体是纯文本、一行一个 URL（此处只推一条），`Content-Type:
     * text/plain`。即使业务失败，HTTP 状态码通常仍是 200，真正的成功/
     * 失败要看响应体 JSON 里的 `success`/`error` 字段——响应体不可解析
     * 或表达业务失败时抛 `SeoPushResponseInvalidException`（取舍 9：
     * ClientError/解析失败/BlockedUrlException 一律不重试）。
     *
     * 「快速收录」（v10 `urlsend/Baidufast`）与实时推送请求形状完全一致，只换
     * token：`$endpoint` 选目标常量，`$tokenKey` 选 `config.seo` 里对应的 token 字段。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('seo')` 的返回值
     */
    private function pushBaidu(string $url, array $cfg, string $endpoint, string $tokenKey): int
    {
        $target      = SeoEndpointRegistry::urlFor($endpoint);
        $endpointUrl = $target . '?' . http_build_query([
            'site'  => $this->baiduSite($cfg),
            'token' => (string) $cfg[$tokenKey],
        ]);

        $response = $this->send($endpointUrl, ['Content-Type' => 'text/plain'], $url);

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            throw new SeoPushResponseInvalidException(SeoPushResponseInvalidException::REASON_INVALID_RESPONSE, '百度推送响应不是合法 JSON：' . $response->body);
        }

        if (array_key_exists('error', $decoded)) {
            $message = is_string($decoded['message'] ?? null) ? $decoded['message'] : (string) $decoded['error'];
            // ：消息只存端点给的原因原文，界面按原因码拼九语前缀
            throw new SeoPushResponseInvalidException(SeoPushResponseInvalidException::REASON_REJECTED, $message);
        }

        if ((int) ($decoded['success'] ?? 0) < 1) {
            throw new SeoPushResponseInvalidException(SeoPushResponseInvalidException::REASON_NOT_ACCEPTED, '百度推送未成功：success=0');
        }

        return $response->status;
    }

    /**
     * 百度推送的 `site` 参数：`seo.baidu_site` 非空照用；为空时照 v10 `http_type . site_url`
     * （`Baidu.php:14`、`Baidufast.php:14`）回退为 `site.url` 的「协议 + 主机[:端口]」，不带路径。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('seo')` 的返回值
     */
    private function baiduSite(array $cfg): string
    {
        $site = trim((string) $cfg['baidu_site']);
        if ($site !== '') {
            return $site;
        }

        $parts = parse_url(trim((string) ($this->configService->get('site')['url'] ?? '')));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Bing/IndexNow 协议：`POST {endpoint}`，JSON body `{host,key,urlList}`。
     * 只看 HTTP 状态码——2xx 成功，4xx/5xx 走 `SafeHttpClient` 同款分类。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('seo')` 的返回值
     */
    private function pushBing(string $url, array $cfg): int
    {
        $target = SeoEndpointRegistry::urlFor(SeoEndpointRegistry::BING);
        $host   = (string) parse_url($url, PHP_URL_HOST);

        $payload = (string) json_encode([
            'host'    => $host,
            'key'     => (string) $cfg['bing_key'],
            'urlList' => [$url],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = $this->send($target, ['Content-Type' => 'application/json; charset=utf-8'], $payload);

        return $response->status;
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $url, array $headers, string $body): SeoPushHttpResponse
    {
        [, $host, $ip] = $this->safeHttpClient->validateForSend($url);

        $response = $this->transport->send($url, $host, $ip, $headers, $body, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);

        if ($response->status >= 500) {
            throw NetworkException::serverError($url, $response->status);
        }

        if ($response->status >= 400) {
            throw NetworkException::clientError($url, $response->status);
        }

        return $response;
    }

    /**
     * @throws ApiException validation_failed
     */
    private function assertValidPushUrl(string $url): void
    {
        if ($url === '' || mb_strlen($url) > self::URL_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($url)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (preg_match('#^https?://\S+$#Di', $url) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * `register()`/`registerBatch()` 共用的每日配额锁 + 计数（独立审核
     * P1-1 返工的教训，抽成一处，避免两个调用点分别维护、分别遗漏）：
     * 事务内先对 `seo_push_quota_lock` 做 `INSERT ... ON DUPLICATE KEY
     * UPDATE` 确保「今天」这一行确定存在，再 `SELECT ... FOR UPDATE`
     * 锁这一行——锁的是一行确定存在的记录（行锁），把同一天的并发登记
     * 请求串行化排队。
     *
     * 下面这个计数也必须是 `lock(true)`（锁定读），不能是普通查询——
     * 实测踩过一次坑：REPEATABLE READ 下，事务的一致性读快照在事务的
     * **第一条语句**（上面那条锁行的 INSERT/SELECT）时就已经确定，之后
     * 同一事务里的**普通**（非锁定）查询都复用那个旧快照，即使这一刻
     * 别的事务已经提交了新数据，普通 COUNT 依然会读到旧快照下的行数
     * （实测两个并发 worker 都读到 `usedToday=0`，即使先完成的那个已经
     * 真的提交了任务行）。`lock(true)` 是锁定读，永远读最新已提交数据，
     * 绕开这个快照。此时再用 `lock(true)` 已经不会像最初的写法那样在
     * 「空区间」上产生死锁——上面那行 `seo_push_quota_lock` 的行锁已经把
     * 同一天的并发登记请求完全串行化，不会有第二个事务同时到达这里跟
     * 自己抢间隙锁（同 `ConfigService::update()`/
     * `TagService::withDeadlockRetry()` 附近「锁一行之后的后续读也要用
     * lock(true) 才能看到最新数据」的既定教训）。
     *
     * 修复前的写法直接对 `seo_push_task` 当天的行**范围**做
     * `SELECT COUNT(*) ... FOR UPDATE`——当天还没有任何行时，InnoDB
     * 对空范围只能加间隙锁，两个并发事务各自拿到互相兼容的间隙锁后
     * 再各自 `INSERT` 进同一间隙，会形成死锁（`SQLSTATE[40001]`）而不是
     * 让其中一个请求干净地拿到 429——见迁移
     * `20260919000302_create_seo_push_quota_lock_table` 的完整分析，以及
     * `tests/Feature/Seo/SeoPushQuotaConcurrencyTest.php` 的真并发复现。
     *
     * **必须在事务内调用**——`lock(true)` 依赖调用方已经开启的事务，
     * 本方法自己不开事务。
     *
     * **`$domain`（阶段 18W-5，类文档「配额维度」）**：真正的配额判定
     * （`COUNT`）按 `domain` 过滤，实现"按域名计"；锁本身（`seo_push_
     * quota_lock`）继续保持"一天一行"，不按域名拆分——同一天内对不同
     * 域名的并发登记请求会被这一把锁整体串行化（牺牲一点点并发度换取
     * 不新增一类"按天+域名"的复合锁维护成本），不影响正确性：锁只是
     * 保证"数出来的 `usedToday` 一定是最新已提交数据"，不需要跟计数
     * 的维度完全一致。同一次 `registerBatch()` 扇出多个站点时，本方法
     * 会在同一个事务里对同一把锁行被反复调用（每个站点各查一次自己
     * 的 `domain`）——`INSERT ... ON DUPLICATE KEY UPDATE` 与
     * `SELECT ... FOR UPDATE` 对同一行重复执行是幂等的，不会重复加锁
     * 出错。
     */
    private function lockQuotaAndCountToday(string $domain): int
    {
        [$todayStart, $tomorrowStart] = self::todayRange();
        $today                        = date('Y-m-d');

        // 保证锁行存在（今天第一次登记时插入，之后每次都命中主键、
        // 原样把 quota_date 更新成它自己，不改变任何数据）。
        /** @var \think\db\Query $lockInsertQuery */
        $lockInsertQuery = Db::name('seo_push_quota_lock');
        $lockInsertQuery->duplicate(['quota_date'])->insert(['quota_date' => $today]);

        // 现在这一行确定存在——锁的是行锁，不是范围的间隙锁。
        Db::name('seo_push_quota_lock')->where('quota_date', $today)->lock(true)->find();

        return (int) Db::name('seo_push_task')
            ->where('created_at', '>=', $todayStart)
            ->where('created_at', '<', $tomorrowStart)
            ->where('domain', $domain)
            ->lock(true)
            ->count();
    }

    /**
     * @return array{0: string, 1: string} [今天 00:00:00, 明天 00:00:00]（服务器本地时区）
     */
    private static function todayRange(): array
    {
        $todayStart    = date('Y-m-d 00:00:00');
        $tomorrowStart = date('Y-m-d 00:00:00', (int) strtotime('+1 day', (int) strtotime($todayStart)));

        return [$todayStart, $tomorrowStart];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'       => (int) $row['id'],
            'endpoint' => (string) $row['endpoint'],
            'url'      => (string) $row['url'],
            // 阶段 18W-5：本列新增前落库的历史行为空串（迁移未回填）。
            'domain'          => array_key_exists('domain', $row) ? (string) $row['domain'] : '',
            'status'          => self::statusToLabel((int) $row['status']),
            'response_status' => $row['response_status']    !== null ? (int) $row['response_status'] : null,
            'error_code'      => ($row['error_code'] ?? '') !== '' ? (string) $row['error_code'] : null,
            'error_message'   => $row['error_message']      !== null ? self::redactQueryCredentials((string) $row['error_message']) : null,
            'created_at'      => (string) $row['created_at'],
            'updated_at'      => (string) $row['updated_at'],
        ];
    }

    private static function statusToLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_QUEUED => 'queued',
            self::STATUS_DONE   => 'done',
            self::STATUS_FAILED => 'failed',
            default             => 'unknown',
        };
    }

    /**
     * @throws ApiException validation_failed
     */
    private static function statusToInt(string $label): int
    {
        return match ($label) {
            'queued' => self::STATUS_QUEUED,
            'done'   => self::STATUS_DONE,
            'failed' => self::STATUS_FAILED,
            default  => throw new ApiException(ErrorCode::ValidationFailed),
        };
    }

    private function withInstallDir(string $path): string
    {
        return InstallDir::prefix($path, $this->installDir ??= InstallDir::current());
    }
}
