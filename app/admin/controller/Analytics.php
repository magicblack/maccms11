<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\analytics\AnalyticsExportService;
use app\common\service\analytics\AnalyticsQueryService;
use app\common\service\analytics\AnalyticsReportService;
use app\common\util\ApiResponse;
use app\common\util\BulkIoAudit;
use app\common\validate\AdminAnalyticsDimensionsValidate;
use app\common\validate\AdminAnalyticsEventsValidate;
use app\common\validate\AdminAnalyticsOverviewValidate;
use app\common\validate\AdminAnalyticsReportValidate;
use app\common\validate\AdminAnalyticsRetentionValidate;
use app\common\validate\AdminAnalyticsTimeseriesValidate;
use think\App;
use think\Response;

/**
 * 数据分析只读端点（阶段 16「AI 与数据分析」计划任务包 16B）。权限点
 * 统一 `analytics.read`，只读 `stat_hour`/`stat_day`/`stat_retention`
 * 三张聚合表（`php think stat:rollup`/`stat:retention` 预计算写入），
 * 不做任何即席重算、不查询任何原始明细表（取舍 6）。业务逻辑全部在
 * `app\common\service\analytics\AnalyticsQueryService`。
 *
 * 四个端点均先做形状校验（Validate），再用 `array_diff_key()` 拦截
 * 未知查询键（同 `ContentQuality` 控制器既定写法），最后调用 Service——
 * 时间范围上限的越界判断（拒绝式 422）在 Service 层完成。
 */
final class Analytics extends BaseController
{
    public function __construct(
        App $app,
        private readonly AnalyticsQueryService $analyticsQueryService,
        private readonly AnalyticsExportService $exportService,
        private readonly AnalyticsReportService $reportService,
    ) {
        parent::__construct($app);
    }

    /** `GET /admin/analytics/overview` */
    public function overview(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsOverviewValidate::class);
        self::assertKnownKeys($query, ['from', 'to']);

        $result = $this->analyticsQueryService->overview((string) $query['from'], (string) $query['to']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** `GET /admin/analytics/timeseries` */
    public function timeseries(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsTimeseriesValidate::class);
        self::assertKnownKeys($query, ['granularity', 'from', 'to']);

        $items = $this->analyticsQueryService->timeseries(
            (string) $query['granularity'],
            (string) $query['from'],
            (string) $query['to'],
        );

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /** `GET /admin/analytics/events` */
    public function events(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsEventsValidate::class);
        self::assertKnownKeys($query, ['granularity', 'from', 'to', 'event_name']);

        $eventName = array_key_exists('event_name', $query) && $query['event_name'] !== ''
            ? (string) $query['event_name']
            : null;

        $items = $this->analyticsQueryService->events(
            (string) $query['granularity'],
            (string) $query['from'],
            (string) $query['to'],
            $eventName,
        );

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /** `GET /admin/analytics/retention` */
    public function retention(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsRetentionValidate::class);
        self::assertKnownKeys($query, ['from', 'to', 'interval_days', 'cohort_type']);

        $intervalDays = array_key_exists('interval_days', $query) && $query['interval_days'] !== ''
            ? (int) $query['interval_days']
            : null;

        $items = $this->analyticsQueryService->retention(
            (string) $query['from'],
            (string) $query['to'],
            $intervalDays,
            (string) ($query['cohort_type'] ?? 'visitor'),
        );

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /** `GET /admin/analytics/report` */
    public function report(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsReportValidate::class);
        self::assertKnownKeys($query, ['from', 'to', 'dim_type']);

        $data = $this->reportService->build((string) $query['from'], (string) $query['to'], (string) ($query['dim_type'] ?? 'device'));

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /** `GET /admin/analytics/dimensions` */
    public function dimensions(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsDimensionsValidate::class);
        self::assertKnownKeys($query, ['dim_type', 'from', 'to']);

        $items = $this->analyticsQueryService->dimensions(
            (string) $query['dim_type'],
            (string) $query['from'],
            (string) $query['to'],
        );

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/analytics/export`：`from`/`to` 必填，`dim_type` 缺省 device，
     * `format` 为 `xlsx`（缺省）或 `pdf`。权限点 `analytics.read`；导出是批量读取动作，写一条不含数据的 `admin_audit`。
     */
    public function export(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAnalyticsReportValidate::class);
        self::assertKnownKeys($query, ['from', 'to', 'dim_type', 'format']);

        $from    = (string) $query['from'];
        $to      = (string) $query['to'];
        $dimType = (string) ($query['dim_type'] ?? 'device');
        $result  = ($query['format'] ?? 'xlsx') === 'pdf'
            ? $this->exportService->pdf($from, $to, $dimType)
            : $this->exportService->xlsx($from, $to, $dimType);

        $response = Response::create($result['content'], 'html')->header([
            'Content-Type'        => $result['mime'],
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
            'X-Trace-Id'          => (string) $this->request->traceId,
        ]);

        BulkIoAudit::record($this->request, $response);

        return $response;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     *
     * @throws ApiException validation_failed
     */
    private static function assertKnownKeys(array $query, array $allowedKeys): void
    {
        $allowed = array_fill_keys($allowedKeys, true);
        if (array_diff_key($query, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
