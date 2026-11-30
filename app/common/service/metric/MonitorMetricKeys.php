<?php

declare(strict_types=1);

namespace app\common\service\metric;

/**
 * v10 监控指标键（，照 v10 `application/common/util/MonitorCollector.php`、`MonitorMetric.php`、
 * `application/common/behavior/MonitorRequest.php`、`MonitorCron.php::collectBiz()`）。
 *
 * 键名与 v10 完全相同；v10 的 `指标|维度` 落到 v11 的 `metric`/`tag`（{@see split()}）。这些键不在
 * `MetricsService::KNOWN_METRICS` 里（那是 `timeseries` 与告警规则的白名单），只经 `GET /admin/metrics/series` 读取。
 * 写入走 `MetricsService::recordMany()`，gauge/counter 的区分见 {@see GAUGES}/{@see COUNTERS}。
 */
final class MonitorMetricKeys
{
    /**
     * 延迟直方图的桶上界（毫秒），11 个上界 => 12 个桶 b0..b11，最后一桶为 (8000, +inf)。照 v10 `MonitorMetric::LATENCY_BOUNDS`
     * （`MonitorMetric.php:27`）：改边界等于换了一把尺子，迁入的 v10 历史与新数据就不可比。
     */
    public const LATENCY_BOUNDS = [50, 100, 200, 300, 500, 800, 1200, 2000, 3000, 5000, 8000];

    /** `GET /admin/metrics/series` 的伪键：按时间桶的直方图算 p95（v11 补充，v10 只在实时面板算）。 */
    public const P95_KEY = 'http.lat.p95';

    /** v10 `Monitor::series` 的键字符集（`admin/controller/Monitor.php:98`）。 */
    public const KEY_PATTERN = '#^[A-Za-z0-9_.\-|/]{1,64}$#';

    /** @var list<string> gauge 指标（`metric` 部分；磁盘两项的维度是挂载点） */
    public const GAUGES = [
        'sys.cpu.pct', 'sys.load1', 'sys.load5', 'sys.load15',
        'sys.mem.used_pct', 'sys.mem.avail_mb', 'sys.swap.used_pct',
        'sys.disk.used_pct', 'sys.disk.free_mb', 'sys.uptime_sec',
        'php.fpm.active', 'php.fpm.idle', 'php.fpm.queue', 'php.fpm.max_children_reached', 'php.fpm.slow_req',
        'php.opcache.hit_pct', 'php.opcache.mem_used_pct',
        'db.threads_connected', 'db.threads_running', 'db.slow_log_on',
        'biz.online', 'biz.pv5m',
        // ：未知身份（visitor_id 为空）的请求量诊断。PV 与会话数都不是人数，只用于判断未知量大小。
        'biz.online_unknown_pv', 'biz.online_unknown_sessions',
        // ：异常访问派生指标（v10 `AbnormalAccessDetector.php:106-111`），单 IP 最大请求数、高危 IP 数
        'sec.cc_max_hits', 'sec.abnormal_ip_high',
    ];

    /** @var list<string> counter 指标（`http.lat.b<i>` 另见 {@see latencyBucketKey()}） */
    public const COUNTERS = [
        'db.slow_queries', 'db.questions',
        'http.req', 'http.2xx', 'http.3xx', 'http.4xx', 'http.5xx', 'http.slow', 'http.lat.sum',
        // ：扫描路径命中次数、被防爬虫拦截次数
        'sec.scan_hits', 'sec.blocked',
    ];

    /**
     * 把毫秒映射到直方图桶下标（v10 `MonitorMetric::latencyBucketIndex()`，`MonitorMetric.php:46-57`）。
     *
     * @return int 0..11
     */
    public static function latencyBucketIndex(int $ms): int
    {
        foreach (self::LATENCY_BOUNDS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return count(self::LATENCY_BOUNDS);
    }

    public static function latencyBucketKey(int $index): string
    {
        return 'http.lat.b' . $index;
    }

    /**
     * 从固定边界直方图估算分位数（v10 `MonitorMetric::estimatePercentile()`，`MonitorMetric.php:253-302`）：桶内均匀分布假设 +
     * 线性插值；目标落在最后一桶 (8000, +inf) 时无法估上界，取 8000 并标记 `clamped`。
     *
     * @param array<int, int|float> $buckets 12 个计数，下标 0..11
     *
     * @return array{value: float, clamped: bool, total: int}|null 无样本为 null
     */
    public static function estimatePercentile(array $buckets, float $q): ?array
    {
        $bounds = self::LATENCY_BOUNDS;
        $n      = count($bounds) + 1;
        $total  = 0;
        for ($i = 0; $i < $n; ++$i) {
            $total += (int) ($buckets[$i] ?? 0);
        }
        if ($total <= 0) {
            return null;
        }

        $q      = min(1.0, max(0.0, $q));
        $target = $q * $total;
        $cum    = 0;
        for ($i = 0; $i < $n; ++$i) {
            $c = (int) ($buckets[$i] ?? 0);
            if ($c <= 0) {
                continue;
            }
            if ($cum + $c >= $target) {
                if ($i === $n - 1) {
                    return ['value' => (float) $bounds[$n - 2], 'clamped' => true, 'total' => $total];
                }
                $lo   = $i === 0 ? 0.0 : (float) $bounds[$i - 1];
                $hi   = (float) $bounds[$i];
                $frac = min(1.0, max(0.0, ($target - $cum) / $c));

                return ['value' => $lo + ($hi - $lo) * $frac, 'clamped' => false, 'total' => $total];
            }
            $cum += $c;
        }

        return ['value' => (float) $bounds[$n - 2], 'clamped' => true, 'total' => $total];
    }

    /**
     * v10 键 → `[metric, tag]`：第一个 `|` 前是 `metric`，后是 `tag`（`sys.disk.used_pct|/` → `['sys.disk.used_pct', '/']`）。
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $key): array
    {
        $pos = strpos($key, '|');

        return $pos === false ? [$key, ''] : [substr($key, 0, $pos), substr($key, $pos + 1)];
    }

    /** v10 HTTP 状态码分类（`MonitorRequest.php:106-114`）。 */
    public static function statusClass(int $code): string
    {
        if ($code >= 500) {
            return '5xx';
        }
        if ($code >= 400) {
            return '4xx';
        }
        if ($code >= 300) {
            return '3xx';
        }

        return '2xx';
    }
}
