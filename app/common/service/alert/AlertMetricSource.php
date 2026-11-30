<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\service\metric\MetricsService;
use app\common\service\metric\MetricsUnavailableException;
use app\common\service\metric\MonitorMetricKeys;
use think\facade\Db;
use think\facade\Log;

/**
 * `source=metric` 告警规则的取值（，照 v10 `AlertEngine::evaluate()`/`evaluateP95()`，`AlertEngine.php:78-150`，
 * 与 `MonitorMetric::aggregate()`，`MonitorMetric.php:188-209`）。
 *
 * 两类指标两条路：
 * - **v11 原生指标**（{@see AlertRuleService::nativeMetrics()}，如 `http_request`、`queue_job_duration`）：沿用 v11 的
 *   `MetricsService::sumRecentMinutes()`，按 `aggregate` 取窗口内的 `count`（次数）或 `sum`（耗时总和）。v10 没有这些指标。
 * - **v10 指标键**（`sys.cpu.pct`、`http.5xx`、`sys.disk.used_pct` + 维度 `/` …）：读 `metric_minute` 窗口 `[now-window, now]` 内每分钟的值
 *   （gauge = `sum_value/event_count`，counter = `event_count`，同 `MetricSeriesService` 的分钟口径），按 v10 `avg|max|min|sum|last` 聚合；
 *   `p95` 把窗口内 12 个延迟桶逐位加总后估分位（分位数不可平均），样本少于 {@see MIN_P95_SAMPLES} 跳过。
 *
 * 返回 null = 样本不足或数据源不可用，调用方跳过这一轮（既不告警也不判恢复：「没有数据」不等于「一切正常」）。
 */
final class AlertMetricSource
{
    /** v10 `AlertEngine::MIN_P95_SAMPLES`：样本太少时分位数没有意义，宁可不报也不误报。 */
    public const MIN_P95_SAMPLES = 20;

    /** @var list<string> v10 指标键可用的聚合方式 */
    public const V10_AGGREGATES = ['avg', 'max', 'min', 'sum', 'last', 'p95'];

    public function __construct(private readonly MetricsService $metricsService)
    {
    }

    /**
     * @param array<string, mixed> $rule
     *
     * @return array{value: float, summary: string}|null
     */
    public function evaluate(array $rule, int $now): ?array
    {
        $metric    = (string) $rule['metric'];
        $tag       = (string) $rule['tag'];
        $aggregate = (string) $rule['aggregate'];
        $window    = max(1, (int) $rule['window_minutes']);

        if (in_array($metric, AlertRuleService::nativeMetrics(), true)) {
            try {
                $agg = $this->metricsService->sumRecentMinutes($metric, $tag, $window);
            } catch (MetricsUnavailableException $e) {
                Log::error(sprintf('alert:evaluate 跳过规则 id=%d（%s）：读取指标失败（Valkey 不可达/超时），本轮不做任何状态变更：%s', (int) $rule['id'], (string) $rule['name'], $e->getMessage()));

                return null;
            }
            $value = $aggregate === 'sum' ? (float) $agg['sum'] : (float) $agg['count'];
        } elseif ($aggregate === 'p95') {
            $value = $this->p95($now - $window * 60, $now);
        } else {
            $value = self::aggregate($this->minuteSeries($metric, $tag, $now - $window * 60, $now), $aggregate);
        }
        if ($value === null) {
            return null;
        }

        $key = $tag !== '' ? $metric . '|' . $tag : $metric;

        return ['value' => $value, 'summary' => sprintf('%s(%s, %dm) = %s', $aggregate, $key, $window, rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.'))];
    }

    /**
     * v10 `MonitorMetric::aggregate()`：空序列返回 null；`last` 取时间最晚的点；未知方式按 `avg`。
     *
     * @param array<int, float> $series 时间戳 => 值
     */
    public static function aggregate(array $series, string $agg): ?float
    {
        if ($series === []) {
            return null;
        }
        $vals = array_values($series);

        switch ($agg) {
            case 'max':
                return (float) max($vals);
            case 'min':
                return (float) min($vals);
            case 'sum':
                return (float) array_sum($vals);
            case 'last':
                ksort($series);

                return (float) end($series);
            default:
                return (float) array_sum($vals) / count($vals);
        }
    }

    /** @return array<int, float> 时间戳 => 每分钟值 */
    private function minuteSeries(string $metric, string $tag, int $from, int $to): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('metric_minute')->where('metric', $metric)->where('tag', $tag)
            ->where('bucket_start', '>=', date('Y-m-d H:i:s', $from))
            ->where('bucket_start', '<=', date('Y-m-d H:i:s', $to))
            ->field('bucket_start, event_count, sum_value, max_value')
            ->select()->toArray();

        $series = [];
        foreach ($rows as $row) {
            $count = (int) $row['event_count'];
            $gauge = $row['max_value'] !== null && $row['sum_value'] !== null && $count > 0;

            $series[(int) strtotime((string) $row['bucket_start'])] = $gauge ? (float) $row['sum_value'] / $count : (float) $count;
        }

        return $series;
    }

    private function p95(int $from, int $to): ?float
    {
        $keys = [];
        for ($i = 0; $i <= count(MonitorMetricKeys::LATENCY_BOUNDS); ++$i) {
            $keys[$i] = MonitorMetricKeys::latencyBucketKey($i);
        }
        /** @var \think\db\Query $query */
        $query = Db::name('metric_minute');
        /** @var array<string, int|string> $sums */
        $sums = $query->whereIn('metric', array_values($keys))->where('tag', '')
            ->where('bucket_start', '>=', date('Y-m-d H:i:s', $from))
            ->where('bucket_start', '<=', date('Y-m-d H:i:s', $to))
            ->group('metric')->column('SUM(event_count)', 'metric');

        $buckets = [];
        foreach ($keys as $i => $key) {
            $buckets[$i] = (int) ($sums[$key] ?? 0);
        }
        $p = MonitorMetricKeys::estimatePercentile($buckets, 0.95);
        if ($p === null || $p['total'] < self::MIN_P95_SAMPLES) {
            return null;
        }

        return (float) $p['value'];
    }
}
