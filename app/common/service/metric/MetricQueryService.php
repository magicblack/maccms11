<?php

declare(strict_types=1);

namespace app\common\service\metric;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\dashboard\QueueBacklogProbe;
use app\common\service\sse\SseConnectionLimiter;
use app\common\util\Clock;
use think\facade\Db;

/**
 * `GET /admin/metrics/{timeseries,snapshot}` 的业务逻辑（阶段 17
 * 「监控与安全」计划任务包 17B）。
 *
 * `timeseries()` 只读预计算聚合表 `metric_hour`/`metric_day`（由
 * `php think metric:rollup` 写入），**时间范围上限沿用阶段 16 取舍 6
 * 的口径**（拒绝式 422，不放行后截断）：与
 * `app\common\service\analytics\AnalyticsQueryService` 完全相同的
 * 数字——`hour` 粒度 31 天、`day` 粒度 366 天。 加 `minute` 粒度（读 `metric_minute`，跨度上限 3 天，数据只保留
 * `monitor.retain_min_days` 天）与 `merge_tags`（同一时间桶内把各 tag 合并成一行：次数、总和相加，最大值取最大，`tag` 为空串——
 * 「服务器性能」曲线要的是全站总量，不必把每条路由都拉回前端再加）。
 *
 * `snapshot()` 是实时读取，**不查询 `metric_hour`/`metric_day`**（那
 * 两张表要等下一次 `metric:rollup` 才会有数据，此刻的意义是"过去某个
 * 已完成的小时/天"，不适合拿来回答"现在"）：
 * - `queue_backlog`：直接复用 `QueueBacklogProbe`（阶段 12B 交付），
 *   不新建第二套积压统计。
 * - `sse_connections`：直接复用 `SseConnectionLimiter::count()`（阶段
 *   9A 交付），不新建第二套连接计数。**这是当前节点自己的计数**——
 *   `SseConnectionLimiter` 的限制本身就是按节点隔离的（见该类文档），
 *   多节点部署下本端点只反映处理这次 `GET` 请求的那个节点，不是全局
 *   汇总（已知限制，详见交付报告）。
 */
final class MetricQueryService
{
    public const TIMESERIES_MAX_RANGE_DAYS_MINUTE = 3;
    public const TIMESERIES_MAX_RANGE_DAYS_HOUR   = 31;
    public const TIMESERIES_MAX_RANGE_DAYS_DAY    = 366;

    public function __construct(
        private readonly QueueBacklogProbe $queueBacklogProbe,
        private readonly SseConnectionLimiter $sseConnectionLimiter,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<int, array{bucket: string, metric: string, tag: string, event_count: int, sum_value: ?float, max_value: ?float, min_value: ?float, avg_value: ?float}>
     *
     * @throws ApiException validation_failed（未知指标名、区间非法或超过上限）
     */
    public function timeseries(string $metric, string $granularity, string $from, string $to, ?string $tag, bool $mergeTags = false): array
    {
        self::assertKnownMetric($metric);

        $maxDays = match ($granularity) {
            'minute' => self::TIMESERIES_MAX_RANGE_DAYS_MINUTE,
            'hour'   => self::TIMESERIES_MAX_RANGE_DAYS_HOUR,
            default  => self::TIMESERIES_MAX_RANGE_DAYS_DAY,
        };
        self::assertRange($from, $to, $maxDays);

        $rows = self::selectRows($granularity, $metric, $from, $to, $tag, $mergeTags);

        return array_map(static function (array $row) use ($metric): array {
            $eventCount = (int) $row['event_count'];
            $sumValue   = $row['sum_value'] !== null ? (float) $row['sum_value'] : null;

            return [
                'bucket'      => (string) $row['bucket'],
                'metric'      => $metric,
                'tag'         => (string) $row['tag'],
                'event_count' => $eventCount,
                'sum_value'   => $sumValue,
                'max_value'   => ($row['max_value'] ?? null) !== null ? (float) $row['max_value'] : null,
                'min_value'   => ($row['min_value'] ?? null) !== null ? (float) $row['min_value'] : null,
                'avg_value'   => $sumValue                   !== null && $eventCount > 0 ? round($sumValue / $eventCount, 4) : null,
            ];
        }, $rows);
    }

    /**
     * @return array{generated_at: string, queue_backlog: array<string, array<string, int>>, sse_connections: int}
     */
    public function snapshot(): array
    {
        $now = $this->clock->now();

        return [
            'generated_at'    => date('Y-m-d H:i:s', (int) $now),
            'queue_backlog'   => $this->queueBacklogProbe->collect(),
            'sse_connections' => $this->sseConnectionLimiter->count($now),
        ];
    }

    /**
     * `minute`/`hour` 读 `metric_minute`/`metric_hour`（`bucket_start` 落在 `[from 00:00:00, to+1天 00:00:00)`），`day` 读
     * `metric_day`（`bucket_date` 落在 `[from, to]`）。`$mergeTags` 时按时间桶分组合并各 tag。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function selectRows(string $granularity, string $metric, string $from, string $to, ?string $tag, bool $mergeTags): array
    {
        [$table, $column] = match ($granularity) {
            'minute' => ['metric_minute', 'bucket_start'],
            'hour'   => ['metric_hour', 'bucket_start'],
            default  => ['metric_day', 'bucket_date'],
        };

        /** @var \think\db\Query $query */
        $query = Db::name($table)->where('metric', $metric);
        if ($column === 'bucket_start') {
            $query->where($column, '>=', $from . ' 00:00:00')->where($column, '<', date('Y-m-d 00:00:00', (int) strtotime($to . ' +1 day')));
        } else {
            $query->where($column, '>=', $from)->where($column, '<=', $to);
        }
        if ($tag !== null) {
            $query->where('tag', $tag);
        }

        if ($mergeTags) {
            $query->field("{$column} AS bucket, '' AS tag, SUM(event_count) AS event_count, SUM(sum_value) AS sum_value, MAX(max_value) AS max_value, MIN(min_value) AS min_value")
                ->group($column)->order($column, 'asc');
        } else {
            $query->field("{$column} AS bucket, tag, event_count, sum_value, max_value, min_value")->order($column, 'asc')->order('tag', 'asc');
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->select()->toArray();

        return $rows;
    }

    /**
     * @throws ApiException validation_failed
     */
    private static function assertKnownMetric(string $metric): void
    {
        if (!in_array($metric, MetricsService::KNOWN_METRICS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 拒绝式时间范围上限（阶段 16 取舍 6 同一口径），写法照抄
     * `AnalyticsQueryService::assertRange()`。
     *
     * @throws ApiException validation_failed
     */
    private static function assertRange(string $from, string $to, int $maxDays): void
    {
        $fromTs = strtotime($from . ' 00:00:00');
        $toTs   = strtotime($to . ' 00:00:00');

        if ($fromTs === false || $toTs === false || $toTs < $fromTs) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $spanDays = (int) round(($toTs - $fromTs) / 86400) + 1;
        if ($spanDays > $maxDays) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
