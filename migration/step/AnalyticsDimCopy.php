<?php

declare(strict_types=1);

namespace migration\step;

use migration\support\AnalyticsMap;

/**
 * `mac_analytics_day_dim`/`mac_analytics_hour_dim` → `stat_day_dim`/`stat_hour_dim` 的共用列换算。
 * v10 恒写 0 的 `new_reg`、`dau`、`order_paid_cnt`、`order_paid_amount`、`ad_click` 不迁；region 维度的省份汉字名换成简码，对应不上的保留原值（展示时回退为原值）。
 */
trait AnalyticsDimCopy
{
    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string>
     */
    private static function dimColumns(array $row, string $computedFallback): array
    {
        $dimType = mb_substr((string) $row['dim_type'], 0, 16);
        $dimKey  = (string) $row['dim_key'];
        if ($dimType === 'region') {
            $dimKey = AnalyticsMap::regionCode($dimKey) ?: $dimKey;
        }
        $computed = AnalyticsMap::datetime((int) $row['updated_at'], $computedFallback);

        return [
            'dim_type'      => $dimType,
            'dim_key'       => mb_substr($dimKey, 0, 100),
            'pv_count'      => (int) $row['pv'],
            'uv_count'      => (int) $row['uv'],
            'session_count' => (int) $row['session_cnt'],
            'computed_at'   => $computed,
            'created_at'    => $computed,
            'updated_at'    => $computed,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string>
     */
    private static function normalizeDim(array $row): array
    {
        return [
            'dim_type'      => (string) $row['dim_type'],
            'dim_key'       => (string) $row['dim_key'],
            'pv_count'      => (int) $row['pv_count'],
            'uv_count'      => (int) $row['uv_count'],
            'session_count' => (int) $row['session_count'],
            'computed_at'   => (string) $row['computed_at'],
            'created_at'    => (string) $row['created_at'],
            'updated_at'    => (string) $row['updated_at'],
        ];
    }
}
