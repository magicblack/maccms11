<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\AnalyticsMap;

/**
 * `mac_analytics_content_day` → `stat_content_day`，键 `(stat_date, mid, content_id)` → `(bucket_date, mid, content_id)`。
 * 全部列照搬，`mid` 原样：v10 聚合只收 1/2/8，8 实为演员页（报表的内容名称补认 `mid=8` → 演员）。`computed_at` 取 `updated_at`，为 0 时取当日。
 */
final class AnalyticsContentDayStep extends CompositeKeyedCopyStep
{
    use OptionalV10Source;

    private const COUNT_COLUMNS = ['type_id', 'view_pv', 'view_uv', 'play_or_read_cnt', 'avg_stay_ms', 'bounce_cnt', 'collect_add', 'want_add', 'order_cnt'];

    public function name(): string
    {
        return 'analytics_content_day';
    }

    protected function sourceTable(): string
    {
        return 'analytics_content_day';
    }

    protected function sourceKeyColumns(): array
    {
        return ['stat_date', 'mid', 'content_id'];
    }

    protected function targetTable(): string
    {
        return 'stat_content_day';
    }

    protected function targetKeyColumns(): array
    {
        return ['bucket_date', 'mid', 'content_id'];
    }

    protected function transform(array $row, Report $report): array
    {
        $out = ['bucket_date' => (string) $row['stat_date'], 'mid' => (int) $row['mid'], 'content_id' => (int) $row['content_id']];
        foreach (self::COUNT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }
        $out['order_amount'] = AnalyticsMap::decimal($row['order_amount'], 9999999999.99);
        $out['computed_at']  = AnalyticsMap::datetime((int) $row['updated_at'], $row['stat_date'] . ' 00:00:00');

        return $out;
    }

    protected function normalize(array $row): array
    {
        $out = ['bucket_date' => (string) $row['bucket_date'], 'mid' => (int) $row['mid'], 'content_id' => (int) $row['content_id']];
        foreach (self::COUNT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }
        $out['order_amount'] = AnalyticsMap::decimal($row['order_amount'], 9999999999.99);
        $out['computed_at']  = (string) $row['computed_at'];

        return $out;
    }
}
