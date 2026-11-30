<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;

/**
 * `mac_analytics_hour_dim` → `stat_hour_dim`。保留 `analytics_hour_id` 为 `id`，`bucket_start` = `stat_hour`，
 * 列换算见 {@see AnalyticsDimCopy}。
 */
final class AnalyticsHourDimStep extends IdKeyedCopyStep
{
    use AnalyticsDimCopy;
    use OptionalV10Source;

    public function name(): string
    {
        return 'analytics_hour_dim';
    }

    protected function sourceTable(): string
    {
        return 'analytics_hour_dim';
    }

    protected function sourceIdColumn(): string
    {
        return 'analytics_hour_id';
    }

    protected function targetTable(): string
    {
        return 'stat_hour_dim';
    }

    protected function transform(array $row, Report $report): array
    {
        return ['id' => (int) $row['analytics_hour_id'], 'bucket_start' => (string) $row['stat_hour']] + self::dimColumns($row, (string) $row['stat_hour']);
    }

    protected function normalize(array $row): array
    {
        return ['id' => (int) $row['id'], 'bucket_start' => (string) $row['bucket_start']] + self::normalizeDim($row);
    }
}
