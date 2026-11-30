<?php

declare(strict_types=1);

namespace app\common\service\alert;

use think\facade\Db;

/**
 * 运营数据异常检测。`source=analytics` 的告警规则走这里取数与判定，
 * 事件生命周期（触发/静默/恢复/通知）与 metric 规则共用 {@see AlertEvaluateService}。
 *
 * 判定逻辑、常量、公式逐项照 v10：小时级指标取 `now-2h` 那一小时、日级取昨天（:68-75）；基线是过去 N 天**同一钟点**（或同一天）的值
 * （:325-340）；稳健 z-score 用中位数 + MAD（`MAD_TO_SIGMA = 1.4826`，:28），三重保护：样本不足、低量、MAD 为 0 退回中位数的 5%（:284-317）；
 * 掉零检测（:152-180）；同比 7 天前、环比上一时段（:190-235）。
 *
 * 取数换成 v11 的表（v10 `fetchValue()`，:346-412）：订单 `payment_order`（`status=1`，按 `paid_at`，v10 `mac_order` 的 `order_status=1`
 * 与 `order_pay_time`）；小时 PV/UV/会话 `stat_hour_dim` 的 `dim_type='all'` 行（v10 `mac_analytics_hour_dim`）；日跳出率由 `stat_day`
 * 的 `bounce_session_count/session_count×100` 现算（v10 `analytics_day_overview.bounce_rate`，同一口径，`AnalyticsAggregator.php:193`）、
 * 日充值 `stat_day.recharge_amount`。没有聚合行 = 那个时段没聚合过，返回 null（不能当 0）；订单直查，没有就是 0。
 */
final class AlertAnalyticsAnomaly
{
    /** MAD -> σ 的一致估计常数（正态分布下 σ ≈ 1.4826 × MAD） */
    public const MAD_TO_SIGMA = 1.4826;

    /** @var list<string> 小时级指标 */
    public const HOURLY_METRICS = [
        'analytics.pv', 'analytics.uv', 'analytics.session_cnt',
        'analytics.order_cnt', 'analytics.order_amount',
    ];

    /** @var list<string> 日级指标 */
    public const DAILY_METRICS = [
        'analytics.bounce_rate', 'analytics.recharge_amount',
    ];

    /** @var list<string> */
    public const DETECT_MODES = ['zscore', 'zerodrop', 'yoy', 'mom'];

    public static function isSupported(string $metric): bool
    {
        return in_array($metric, self::HOURLY_METRICS, true) || in_array($metric, self::DAILY_METRICS, true);
    }

    /**
     * @param array<string, mixed> $rule
     *
     * @return array{hit: bool, value: float, baseline: float, z: float, summary: string}|null null = 样本不足 / 低量保护 / 数据源缺失 -> 跳过
     */
    public function detect(array $rule, int $now): ?array
    {
        $metric = (string) $rule['metric'];
        if (!self::isSupported($metric)) {
            return null;
        }

        $param    = self::param((string) ($rule['detect_param'] ?? ''));
        $isHourly = in_array($metric, self::HOURLY_METRICS, true);
        // 小时级取 now-2h（聚合任务每小时最多跑一次、时刻不定，留两小时余量），日级取昨天。
        $target = $isHourly ? intdiv($now, 3600) * 3600 - 7200 : (int) strtotime(date('Y-m-d', $now - 86400));

        $cur = $this->fetchValue($metric, $target, $isHourly);
        if ($cur === null) {
            return null;
        }

        $samples = $this->baselineSamples($metric, $target, $isHourly, $param['baseline_days']);

        return match ((string) $rule['detect_mode']) {
            'zerodrop' => self::detectZeroDrop($metric, $cur, $samples, $param, $target, $isHourly),
            'yoy'      => $this->detectRatio($metric, $cur, $target, $isHourly, $rule, $param, 7),
            'mom'      => $this->detectRatio($metric, $cur, $target, $isHourly, $rule, $param, 0),
            default    => self::detectZScore($metric, $cur, $samples, $rule, $param, $target, $isHourly),
        };
    }

    /**
     * @param list<float>                                                                $samples
     * @param array<string, mixed>                                                       $rule
     * @param array{k: float, baseline_days: int, min_sample: int, min_abs: float}       $param
     *
     * @return array{hit: bool, value: float, baseline: float, z: float, summary: string}|null
     */
    private static function detectZScore(string $metric, float $cur, array $samples, array $rule, array $param, int $target, bool $isHourly): ?array
    {
        $r = self::robustZ($cur, $samples, $param['min_sample'], $param['min_abs']);
        if ($r === null) {
            return null;
        }

        $k  = $param['k'];
        $op = (string) $rule['comparator'];
        if ($op === 'lt' || $op === 'lte') {
            $hit = $r['z'] < -$k;
        } elseif ($op === 'gt' || $op === 'gte') {
            $hit = $r['z'] > $k;
        } else {
            $hit = abs($r['z']) > $k;
        }

        return [
            'hit'      => $hit,
            'value'    => $cur,
            'baseline' => $r['median'],
            'z'        => $r['z'],
            'summary'  => sprintf('%s @ %s = %s (baseline %s, z=%.2f, k=%.1f)', $metric, self::label($target, $isHourly), self::fmt($cur), self::fmt($r['median']), $r['z'], $k),
        ];
    }

    /**
     * 掉零：历史有量（中位数不低于 `min_abs`）而当前为 0 就触发，不靠 z-score（历史波动大时 z 可能到不了 -k 而漏报）。
     *
     * @param list<float>                                                          $samples
     * @param array{k: float, baseline_days: int, min_sample: int, min_abs: float} $param
     *
     * @return array{hit: bool, value: float, baseline: float, z: float, summary: string}|null
     */
    private static function detectZeroDrop(string $metric, float $cur, array $samples, array $param, int $target, bool $isHourly): ?array
    {
        if (count($samples) < $param['min_sample']) {
            return null;
        }
        $med = self::median($samples);
        if ($med < $param['min_abs']) {
            return null;
        }

        return [
            'hit'      => $cur <= 0.0,
            'value'    => $cur,
            'baseline' => $med,
            'z'        => 0.0,
            'summary'  => sprintf('%s @ %s = %s (baseline %s) -- zero-drop check', $metric, self::label($target, $isHourly), self::fmt($cur), self::fmt($med)),
        ];
    }

    /**
     * 同比（7 天前，星期几相同才可比）/ 环比（上一时段）。
     *
     * @param array<string, mixed>                                                 $rule
     * @param array{k: float, baseline_days: int, min_sample: int, min_abs: float} $param
     *
     * @return array{hit: bool, value: float, baseline: float, z: float, summary: string}|null
     */
    private function detectRatio(string $metric, float $cur, int $target, bool $isHourly, array $rule, array $param, int $daysBack): ?array
    {
        if ($daysBack > 0) {
            $baseTarget = $isHourly ? $target - $daysBack * 86400 : (int) strtotime('-' . $daysBack . ' day', $target);
        } else {
            $baseTarget = $isHourly ? $target - 3600 : (int) strtotime('-1 day', $target);
        }

        $base = $this->fetchValue($metric, $baseTarget, $isHourly);
        if ($base === null || $base < $param['min_abs']) {
            return null;
        }

        $dev       = ($cur - $base) / max(1.0, abs($base));
        $threshold = abs((float) $rule['threshold']);
        $op        = (string) $rule['comparator'];
        if ($op === 'lt' || $op === 'lte') {
            $hit = $dev < -$threshold;
        } elseif ($op === 'gt' || $op === 'gte') {
            $hit = $dev > $threshold;
        } else {
            $hit = abs($dev) > $threshold;
        }

        return [
            'hit'      => $hit,
            'value'    => $cur,
            'baseline' => $base,
            'z'        => $dev,
            'summary'  => sprintf('%s @ %s = %s vs %s (%+.1f%%)', $metric, self::label($target, $isHourly), self::fmt($cur), self::fmt($base), $dev * 100),
        ];
    }

    /** @param list<float> $xs */
    public static function median(array $xs): float
    {
        $n = count($xs);
        if ($n === 0) {
            return 0.0;
        }
        $vals = $xs;
        sort($vals, SORT_NUMERIC);
        $mid = intdiv($n, 2);
        if ($n % 2 === 1) {
            return (float) $vals[$mid];
        }

        return ((float) $vals[$mid - 1] + (float) $vals[$mid]) / 2.0;
    }

    /**
     * 中位数绝对偏差。
     *
     * @param list<float> $xs
     */
    public static function mad(array $xs, float $med): float
    {
        if ($xs === []) {
            return 0.0;
        }
        $dev = [];
        foreach ($xs as $x) {
            $dev[] = abs((float) $x - $med);
        }

        return self::median($dev);
    }

    /**
     * 稳健 z-score，三重保护：样本不足、低量（中位数低于 `min_abs`）、MAD 为 0（退回 `max(1, 中位数×5%)` 作尺度）。
     *
     * @param list<float> $samples
     *
     * @return array{z: float, median: float, sigma: float}|null
     */
    public static function robustZ(float $cur, array $samples, int $minSample, float $minAbs): ?array
    {
        if (count($samples) < $minSample) {
            return null;
        }

        $med = self::median($samples);
        if ($med < $minAbs) {
            return null;
        }

        $sigma = self::MAD_TO_SIGMA * self::mad($samples, $med);
        if ($sigma < 1e-6) {
            $sigma = max(1.0, $med * 0.05);
        }

        return ['z' => ($cur - $med) / $sigma, 'median' => $med, 'sigma' => $sigma];
    }

    /**
     * 过去 N 天（钳到 3-60）同一钟点（或同一天）的样本，不含目标时段本身；没有数据的时段不计入。
     *
     * @return list<float>
     */
    public function baselineSamples(string $metric, int $target, bool $isHourly, int $baselineDays): array
    {
        $baselineDays = min(60, max(3, $baselineDays));
        $out          = [];
        for ($d = 1; $d <= $baselineDays; ++$d) {
            $t = $isHourly ? $target - $d * 86400 : (int) strtotime('-' . $d . ' day', $target);
            $v = $this->fetchValue($metric, $t, $isHourly);
            if ($v !== null) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * @param int $ts 小时级：该小时起点；日级：该日 00:00
     *
     * @return float|null null = 该时段没有聚合行
     */
    public function fetchValue(string $metric, int $ts, bool $isHourly): ?float
    {
        if ($metric === 'analytics.order_cnt' || $metric === 'analytics.order_amount') {
            $query = Db::name('payment_order')->where('status', 1)
                ->where('paid_at', '>=', date('Y-m-d H:i:s', $ts))
                ->where('paid_at', '<=', date('Y-m-d H:i:s', $ts + ($isHourly ? 3599 : 86399)));

            return $metric === 'analytics.order_cnt' ? (float) $query->count() : (float) $query->sum('price');
        }

        if ($isHourly) {
            $column = ['analytics.pv' => 'pv_count', 'analytics.uv' => 'uv_count', 'analytics.session_cnt' => 'session_count'][$metric] ?? null;
            if ($column === null) {
                return null;
            }
            $value = Db::name('stat_hour_dim')->where('bucket_start', date('Y-m-d H:00:00', $ts))
                ->where('dim_type', 'all')->where('dim_key', '')->value($column);

            return $value === null ? null : (float) $value;
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('stat_day')->where('bucket_date', date('Y-m-d', $ts))
            ->field('session_count, bounce_session_count, recharge_amount')->find();
        if ($row === null) {
            return null;
        }
        if ($metric === 'analytics.recharge_amount') {
            return (float) $row['recharge_amount'];
        }
        if ($metric === 'analytics.bounce_rate') {
            $sessions = (int) $row['session_count'];

            return $sessions > 0 ? round((int) $row['bounce_session_count'] * 100 / $sessions, 2) : 0.0;
        }

        return null;
    }

    /**
     * v10 `param()`（:447-461）：`k` 下限 1、默认 3；`baseline_days` 默认 14；`min_sample` 下限 3、默认 7；`min_abs` 下限 0、默认 50。
     *
     * @return array{k: float, baseline_days: int, min_sample: int, min_abs: float}
     */
    public static function param(string $raw): array
    {
        $raw = trim($raw);
        $p   = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($p)) {
            $p = [];
        }

        return [
            'k'             => isset($p['k'])             && is_numeric($p['k']) ? max(1.0, (float) $p['k']) : 3.0,
            'baseline_days' => isset($p['baseline_days']) && is_numeric($p['baseline_days']) ? (int) $p['baseline_days'] : 14,
            'min_sample'    => isset($p['min_sample'])    && is_numeric($p['min_sample']) ? max(3, (int) $p['min_sample']) : 7,
            'min_abs'       => isset($p['min_abs'])       && is_numeric($p['min_abs']) ? max(0.0, (float) $p['min_abs']) : 50.0,
        ];
    }

    private static function label(int $ts, bool $isHourly): string
    {
        return $isHourly ? date('Y-m-d H:00', $ts) : date('Y-m-d', $ts);
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
