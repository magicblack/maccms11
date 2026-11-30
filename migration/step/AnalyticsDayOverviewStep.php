<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\AnalyticsMap;

/**
 * `mac_analytics_day_overview` → `stat_day`，键 `stat_date` → `bucket_date`。v10 聚合结果即权威，不重算。
 *
 * - `pv/uv/session_cnt` → `*_count`；`bounce_session_count` 由跳出率反算（v11 只存计数，比率现算）。
 * - `event_counts` = `ad_impression`/`ad_click` 中大于 0 的项；#735 新增的 17 列逐列照搬。
 * - `computed_at` 取 `updated_at`，为 0 时取当日 00:00:00。
 */
final class AnalyticsDayOverviewStep extends CompositeKeyedCopyStep
{
    use OptionalV10Source;

    /** v11 `decimal(12,2)` 上限（v10 是 `decimal(14,2)`，超出的钳到上限，否则整块写入报 Data too long）。 */
    private const AMOUNT_MAX = 9999999999.99;

    /** 照搬的整数列（与 v10 同名）。 */
    private const INT_COLUMNS = ['new_reg', 'user_login_dau', 'user_active_mau', 'order_paid_cnt', 'ad_impression', 'ad_click', 'avg_session_duration_sec', 'pv_web', 'pv_h5', 'pv_android', 'pv_ios', 'pv_other'];

    /** 照搬的两位小数列（与 v10 同名）=> 上限。 */
    private const DECIMAL_COLUMNS = ['order_paid_amount' => self::AMOUNT_MAX, 'recharge_amount' => self::AMOUNT_MAX, 'retention_d1' => 100.0, 'retention_d7' => 100.0, 'retention_d30' => 100.0];

    public function name(): string
    {
        return 'analytics_day_overview';
    }

    protected function sourceTable(): string
    {
        return 'analytics_day_overview';
    }

    protected function sourceKeyColumns(): array
    {
        return ['stat_date'];
    }

    protected function targetTable(): string
    {
        return 'stat_day';
    }

    protected function targetKeyColumns(): array
    {
        return ['bucket_date'];
    }

    protected function transform(array $row, Report $report): array
    {
        $sessions = (int) $row['session_cnt'];
        $events   = array_filter(['ad_impression' => (int) $row['ad_impression'], 'ad_click' => (int) $row['ad_click']], static fn (int $n): bool => $n > 0);
        $computed = AnalyticsMap::datetime((int) $row['updated_at'], $row['stat_date'] . ' 00:00:00');
        $out      = [
            'bucket_date'          => (string) $row['stat_date'],
            'pv_count'             => (int) $row['pv'],
            'uv_count'             => (int) $row['uv'],
            'session_count'        => $sessions,
            'bounce_session_count' => (int) round((float) $row['bounce_rate'] * $sessions / 100),
            'event_counts'         => $events === [] ? null : (string) json_encode($events),
            'computed_at'          => $computed,
            'created_at'           => $computed,
            'updated_at'           => $computed,
        ];
        foreach (self::INT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }
        foreach (self::DECIMAL_COLUMNS as $column => $max) {
            $out[$column] = AnalyticsMap::decimal($row[$column], $max);
        }

        return $out;
    }

    protected function normalize(array $row): array
    {
        $out = [
            'bucket_date'          => (string) $row['bucket_date'],
            'pv_count'             => (int) $row['pv_count'],
            'uv_count'             => (int) $row['uv_count'],
            'session_count'        => (int) $row['session_count'],
            'bounce_session_count' => (int) $row['bounce_session_count'],
            'event_counts'         => AnalyticsMap::normalizeJson($row['event_counts']),
            'computed_at'          => (string) $row['computed_at'],
            'created_at'           => (string) $row['created_at'],
            'updated_at'           => (string) $row['updated_at'],
        ];
        foreach (self::INT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }
        foreach (self::DECIMAL_COLUMNS as $column => $max) {
            $out[$column] = AnalyticsMap::decimal($row[$column], $max);
        }

        return $out;
    }
}
