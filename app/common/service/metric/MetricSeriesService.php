<?php

declare(strict_types=1);

namespace app\common\service\metric;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\Clock;
use think\facade\Db;

/**
 * `GET /admin/metrics/series`（，照 v10 `admin/controller/Monitor.php:79-139` `series` 与
 * `MonitorMetric::fetchSeries()`/`pickGranularity()`，`MonitorMetric.php:108-180`）。
 *
 * - 键：v10 指标键（{@see MonitorMetricKeys::split()} 拆成 `metric`/`tag` 精确匹配），不在清单里的合法键照 v10 返回全 `null`。
 * - 粒度：窗口起点在分钟保留期内（`now - retain_min_days*86400 + 43200`，v10 留半天余量）读 `metric_minute`，否则读 `metric_hour`。
 * - 取值：gauge（`max_value` 非空）= `sum_value/event_count`；counter 分钟 = `event_count`，小时 = `event_count/minute_count`
 *   （v10 小时表 `val_avg` 是每分钟平均，`fetchSeries()` 小时粒度读的就是它）；`minute_count` 为空的旧行按 `event_count`。
 * - 时间轴按步长对齐，缺点 `null`（v10：cron 漏跑的分钟应当看得出是断的，不插值）。
 * - 伪键 `http.lat.p95`：每个时间桶的 12 个延迟桶按 {@see MonitorMetricKeys::estimatePercentile()} 求 0.95 分位。
 */
final class MetricSeriesService
{
    /** @var array<string, int> v10 六档区间（秒） */
    public const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '72h' => 259200, '7d' => 604800, '30d' => 2592000];

    public const MAX_KEYS = 20;

    public function __construct(private readonly ConfigService $configService, private readonly Clock $clock)
    {
    }

    /**
     * @return array{keys: list<string>, granularity: string, step: int, data: list<list<float|int|null>>}
     *
     * @throws ApiException validation_failed（区间非法、没有合法键、键超过 20 个）
     */
    public function series(string $keysParam, string $range): array
    {
        if (!isset(self::RANGES[$range])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $keys = [];
        foreach (explode(',', $keysParam) as $key) {
            $key = trim($key);
            if ($key !== '' && preg_match(MonitorMetricKeys::KEY_PATTERN, $key) === 1 && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        if ($keys === [] || count($keys) > self::MAX_KEYS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $to          = (int) $this->clock->now();
        $from        = $to - self::RANGES[$range];
        $granularity = $this->pickGranularity($from, $to);
        $step        = $granularity === 'hour' ? 3600 : 60;

        $pairs = [];
        foreach ($keys as $key) {
            if ($key === MonitorMetricKeys::P95_KEY) {
                for ($i = 0; $i <= count(MonitorMetricKeys::LATENCY_BOUNDS); ++$i) {
                    $pairs[MonitorMetricKeys::latencyBucketKey($i)] = [MonitorMetricKeys::latencyBucketKey($i), ''];
                }

                continue;
            }
            $pairs[$key] = MonitorMetricKeys::split($key);
        }
        $points = $this->fetch($pairs, $granularity, $from, $to);

        $start = intdiv($from, $step) * $step;
        $axis  = [];
        for ($t = $start; $t <= $to; $t += $step) {
            $axis[] = $t;
        }
        $data = [$axis];
        foreach ($keys as $key) {
            $values = [];
            foreach ($axis as $t) {
                $values[] = $key === MonitorMetricKeys::P95_KEY ? $this->p95At($points, $t) : ($points[$key][$t]['value'] ?? null);
            }
            $data[] = $values;
        }

        return ['keys' => $keys, 'granularity' => $granularity, 'step' => $step, 'data' => $data];
    }

    /**
     * 分钟粒度原始点（，`Monitor::live()` 用，照 v10 `MonitorMetric::fetchSeries($keys, $from, $to, 'min')`）：
     * 键 => [分钟起点 unix 秒 => 值]，按时间升序；只取 `from <= 分钟起点 <= to`（v10 `stat_min >= ?`，不向下取整）；没有点的键为空数组。
     * 取值口径同 {@see series()}：gauge 为分钟均值，counter 为分钟计数。
     *
     * @param list<string> $keys v10 指标键
     *
     * @return array<string, array<int, float>>
     */
    public function minutePoints(array $keys, int $from, int $to): array
    {
        $pairs = [];
        foreach ($keys as $key) {
            $pairs[$key] = MonitorMetricKeys::split($key);
        }
        $points = $this->fetch($pairs, 'min', $from, $to);

        $out = [];
        foreach ($keys as $key) {
            $values = [];
            foreach ($points[$key] ?? [] as $t => $point) {
                if ($t >= $from) {
                    $values[$t] = $point['value'];
                }
            }
            ksort($values);
            $out[$key] = $values;
        }

        return $out;
    }

    /**
     * 分钟指标在保留策略内的最新点：每个键最多一个，用于实时面板判断采样是否过期。
     *
     * 下界与 {@see MetricPruneService::pruneMinutes()} 的删除线一致（`monitor.retain_min_days` 钳到 1–14 天），
     * 因此超过 1 小时但尚未被清理的采样仍能取到时刻；只按 `(metric, tag, bucket_start)` 索引取最新一行，
     * 不把整个保留窗口的分钟序列拉进内存。
     *
     * @param list<string> $keys v10 指标键
     *
     * @return array<string, array<int, float>> 键 => [分钟起点 unix 秒 => 值]；没有点为空数组
     */
    public function latestMinutePoints(array $keys, int $now): array
    {
        $pairs = [];
        foreach ($keys as $key) {
            $pairs[$key] = MonitorMetricKeys::split($key);
        }

        $days = min(14, max(1, (int) ($this->configService->get('monitor')['retain_min_days'] ?? 3)));
        $from = $now - $days * 86400;
        $out  = [];
        foreach ($keys as $key) {
            [$metric, $tag] = $pairs[$key];
            /** @var array<string, mixed>|null $row */
            $row = Db::name('metric_minute')
                ->where('metric', $metric)
                ->where('tag', $tag)
                ->where('bucket_start', '>=', date('Y-m-d H:i:s', $from))
                ->where('bucket_start', '<=', date('Y-m-d H:i:s', $now))
                ->field('bucket_start, event_count, sum_value, max_value')
                ->order('bucket_start', 'desc')
                ->find();

            $out[$key] = [];
            if (is_array($row)) {
                $out[$key][(int) strtotime((string) $row['bucket_start'])] = $this->pointValue($row, 'min');
            }
        }

        return $out;
    }

    /**
     * 窗口内合并后的延迟直方图：
     * 12 个桶各自把 `from <= 分钟起点 <= to` 的计数求和。分位数必须从合并后的直方图算，不能对每分钟的 p95 取平均。
     *
     * @return array<int, int> 下标 0..11
     */
    public function latencyHistogram(int $from, int $to): array
    {
        $n     = count(MonitorMetricKeys::LATENCY_BOUNDS) + 1;
        $pairs = [];
        for ($i = 0; $i < $n; ++$i) {
            $pairs[MonitorMetricKeys::latencyBucketKey($i)] = [MonitorMetricKeys::latencyBucketKey($i), ''];
        }
        $points = $this->fetch($pairs, 'min', $from, $to);

        $buckets = [];
        for ($i = 0; $i < $n; ++$i) {
            $sum = 0;
            foreach ($points[MonitorMetricKeys::latencyBucketKey($i)] ?? [] as $t => $point) {
                if ($t >= $from) {
                    $sum += $point['count'];
                }
            }
            $buckets[$i] = $sum;
        }

        return $buckets;
    }

    /** v10 `pickGranularity()`：保留天数钳到 1–14，留半天余量，避免取到被清理了一半的分钟数据。 */
    private function pickGranularity(int $from, int $now): string
    {
        $days = min(14, max(1, (int) ($this->configService->get('monitor')['retain_min_days'] ?? 3)));

        return $from >= $now - $days * 86400 + 43200 ? 'min' : 'hour';
    }

    /**
     * @param array<string, array{0: string, 1: string}> $pairs 键 => [metric, tag]
     *
     * @return array<string, array<int, array{value: float, count: int}>> 键 => 时间戳 => 点
     */
    private function fetch(array $pairs, string $granularity, int $from, int $to): array
    {
        $table   = $granularity === 'hour' ? 'metric_hour' : 'metric_minute';
        $columns = 'metric, tag, bucket_start, event_count, sum_value, max_value' . ($granularity === 'hour' ? ', minute_count' : '');
        $byPair  = [];
        foreach ($pairs as $key => [$metric, $tag]) {
            $byPair[$metric . '|' . $tag] = $key;
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name($table)
            ->whereIn('metric', array_values(array_unique(array_column($pairs, 0))))
            ->whereIn('tag', array_values(array_unique(array_column($pairs, 1))))
            ->where('bucket_start', '>=', date('Y-m-d H:i:s', $from - $from % ($granularity === 'hour' ? 3600 : 60)))
            ->where('bucket_start', '<=', date('Y-m-d H:i:s', $to))
            ->field($columns)
            ->select()
            ->toArray();

        $points = [];
        foreach ($rows as $row) {
            $key = $byPair[$row['metric'] . '|' . $row['tag']] ?? null;
            if ($key === null) {
                continue;
            }
            $count                                                        = (int) $row['event_count'];
            $value                                                        = $this->pointValue($row, $granularity);
            $points[$key][(int) strtotime((string) $row['bucket_start'])] = ['value' => $value, 'count' => $count];
        }

        return $points;
    }

    /**
     * 与 v10 `fetchSeries()` 相同的取值：gauge 取窗口均值，小时 counter 取每分钟均值，分钟 counter 取计数。
     *
     * @param array<string, mixed> $row
     */
    private function pointValue(array $row, string $granularity): float
    {
        $count = (int) $row['event_count'];
        if ($row['max_value'] !== null && $row['sum_value'] !== null && $count > 0) {
            $value = (float) $row['sum_value'] / $count;
        } elseif ($granularity === 'hour' && (int) ($row['minute_count'] ?? 0) > 0) {
            $value = $count / (int) $row['minute_count'];
        } else {
            $value = (float) $count;
        }

        return round($value, 4);
    }

    /** @param array<string, array<int, array{value: float, count: int}>> $points */
    private function p95At(array $points, int $t): ?float
    {
        $buckets = [];
        for ($i = 0; $i <= count(MonitorMetricKeys::LATENCY_BOUNDS); ++$i) {
            $buckets[$i] = $points[MonitorMetricKeys::latencyBucketKey($i)][$t]['count'] ?? 0;
        }
        $p = MonitorMetricKeys::estimatePercentile($buckets, 0.95);

        return $p === null ? null : round($p['value'], 2);
    }
}
