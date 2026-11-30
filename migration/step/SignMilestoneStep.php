<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_sign_milestone` → `sign_milestone`。保留 `milestone_id`；天数、积分、排序、状态原样。
 *
 * v10 这张表有两个版本：全新安装（`install.sql:1699-1717`）带 `milestone_name`/`milestone_icon`/`milestone_desc`，
 * 从旧版升级建出来的（`data/update/database.php:851-867`）没有这三列。缺列时落空串，与 v10 当时的展示一致（v10 本来就没有名称）。
 */
final class SignMilestoneStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'sign_milestone';
    }

    protected function sourceTable(): string
    {
        return 'sign_milestone';
    }

    protected function sourceIdColumn(): string
    {
        return 'milestone_id';
    }

    protected function targetTable(): string
    {
        return 'sign_milestone';
    }

    /** ：全新安装的出厂签到里程碑（`V10FactorySeed`）。 */
    protected function factorySeedTable(): string
    {
        return 'sign_milestone';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'          => (int) $row['milestone_id'],
            'name'        => mb_substr((string) ($row['milestone_name'] ?? ''), 0, 100),
            'days'        => (int) $row['milestone_days'],
            'points'      => (int) $row['milestone_points'],
            'icon'        => mb_substr((string) ($row['milestone_icon'] ?? ''), 0, 255),
            'description' => mb_substr((string) ($row['milestone_desc'] ?? ''), 0, 255),
            'sort'        => (int) $row['milestone_sort'],
            'status'      => (int) $row['milestone_status'],
            'created_at'  => Convert::unixToDatetime((int) $row['milestone_time_add']),
            'updated_at'  => Convert::unixToDatetime((int) $row['milestone_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'days'        => (int) $row['days'],
            'points'      => (int) $row['points'],
            'icon'        => (string) $row['icon'],
            'description' => (string) $row['description'],
            'sort'        => (int) $row['sort'],
            'status'      => (int) $row['status'],
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at'  => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
