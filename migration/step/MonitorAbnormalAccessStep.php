<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;

/**
 * `mac_monitor_abnormal_access` → `monitor_abnormal_access`。逐列照搬、保留 `access_id`，列名列宽与 v10 相同
 * （`install.sql:2195-2219`）；`updated_at` 仍是 UNIX 秒（v11 表同 v10 存整数）。源表属 v10 监控子系统，没有这张表的 v10
 * 按无数据结束（{@see OptionalV10Source}）。
 */
final class MonitorAbnormalAccessStep extends IdKeyedCopyStep
{
    use OptionalV10Source;

    /** 整数列（目标表同名同型） */
    private const INT_COLUMNS = ['stat_min', 'hit_cnt', 'err4_cnt', 'err5_cnt', 'scan_cnt', 'bad_ua_cnt', 'blocked_cnt', 'risk_score', 'access_level', 'updated_at'];

    public function name(): string
    {
        return 'monitor_abnormal_access';
    }

    protected function sourceTable(): string
    {
        return 'monitor_abnormal_access';
    }

    protected function sourceIdColumn(): string
    {
        return 'access_id';
    }

    protected function targetTable(): string
    {
        return 'monitor_abnormal_access';
    }

    protected function transform(array $row, Report $report): array
    {
        $out = [
            'id'        => (int) $row['access_id'],
            'access_ip' => mb_substr((string) $row['access_ip'], 0, 45),
            'last_ua'   => mb_substr((string) $row['last_ua'], 0, 255),
            'last_path' => mb_substr((string) $row['last_path'], 0, 255),
        ];
        foreach (self::INT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }

        return $out;
    }

    protected function normalize(array $row): array
    {
        $out = [
            'id'        => (int) $row['id'],
            'access_ip' => (string) $row['access_ip'],
            'last_ua'   => (string) $row['last_ua'],
            'last_path' => (string) $row['last_path'],
        ];
        foreach (self::INT_COLUMNS as $column) {
            $out[$column] = (int) $row[$column];
        }

        return $out;
    }
}
