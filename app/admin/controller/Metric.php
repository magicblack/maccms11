<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\metric\MetricQueryService;
use app\common\service\metric\MetricSeriesService;
use app\common\util\ApiResponse;
use app\common\validate\AdminMetricTimeseriesValidate;
use think\App;
use think\Response;

/**
 * 指标只读端点（阶段 17「监控与安全」计划任务包 17B）。权限点统一
 * `metric.read`。`timeseries` 只读预计算聚合表 `metric_hour`/
 * `metric_day`（`php think metric:rollup` 预计算写入），`snapshot`
 * 是实时读取（队列积压、SSE 连接数），两者均不做即席重算。业务逻辑
 * 全部在 `app\common\service\metric\MetricQueryService`，写法照抄
 * `app\admin\controller\Analytics`（先 Validate 形状校验，再
 * `array_diff_key()` 拦截未知查询键，最后调用 Service）。
 */
final class Metric extends BaseController
{
    public function __construct(
        App $app,
        private readonly MetricQueryService $metricQueryService,
        private readonly MetricSeriesService $metricSeriesService,
    ) {
        parent::__construct($app);
    }

    /** `GET /admin/metrics/timeseries` */
    public function timeseries(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminMetricTimeseriesValidate::class);
        self::assertKnownKeys($query, ['metric', 'granularity', 'from', 'to', 'tag', 'merge_tags']);

        $tag = array_key_exists('tag', $query) && $query['tag'] !== '' ? (string) $query['tag'] : null;

        $items = $this->metricQueryService->timeseries(
            (string) $query['metric'],
            (string) $query['granularity'],
            (string) $query['from'],
            (string) $query['to'],
            $tag,
            (string) ($query['merge_tags'] ?? '0') === '1',
        );

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /** `GET /admin/metrics/series`：`keys` 必填，`range` 缺省 `6h`。 */
    public function series(): Response
    {
        $query = $this->request->get();
        self::assertKnownKeys($query, ['keys', 'range']);
        $keys  = $query['keys']  ?? null;
        $range = $query['range'] ?? '6h';
        if (!is_string($keys) || !is_string($range) || strlen($keys) > 1300) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->metricSeriesService->series($keys, $range), (string) $this->request->traceId);
    }

    /** `GET /admin/metrics/snapshot` */
    public function snapshot(): Response
    {
        $query = $this->request->get();
        self::assertKnownKeys($query, []);

        $result = $this->metricQueryService->snapshot();

        return ApiResponse::ok($result, (string) $this->request->traceId);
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
