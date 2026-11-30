<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;

/**
 * `mac_analytics_day_dim` → `stat_day_dim`。保留 `analytics_day_id` 为 `id`，列换算见 {@see AnalyticsDimCopy}。
 */
final class AnalyticsDayDimStep extends IdKeyedCopyStep
{
    use AnalyticsDimCopy;
    use OptionalV10Source;

    public function name(): string
    {
        return 'analytics_day_dim';
    }

    protected function sourceTable(): string
    {
        return 'analytics_day_dim';
    }

    protected function sourceIdColumn(): string
    {
        return 'analytics_day_id';
    }

    protected function targetTable(): string
    {
        return 'stat_day_dim';
    }

    protected function transform(array $row, Report $report): array
    {
        return ['id' => (int) $row['analytics_day_id'], 'bucket_date' => (string) $row['stat_date']] + self::dimColumns($row, $row['stat_date'] . ' 00:00:00');
    }

    protected function normalize(array $row): array
    {
        return ['id' => (int) $row['id'], 'bucket_date' => (string) $row['bucket_date']] + self::normalizeDim($row);
    }
}
