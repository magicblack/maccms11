<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_task` → `task`。保留 `task_id`——`ContentI18nStep('task')` 按 `task.id = v10 task_id` 挂译文，
 * 所以本步骤排在它之前。类型（1 每日 / 2 新手）、动作标识、积分、目标值原样：v11 签到积分同样取 `action=daily_sign` 的启用任务
 * （`SignInService.php:60-66`），`post_comment`/`watch_vod` 在 v10 与 v11 都只靠旧入口 `report_progress` 推进
 * （`LegacyTaskApiService::REPORTABLE_ACTIONS`），不改写。
 */
final class TaskStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'task';
    }

    protected function sourceTable(): string
    {
        return 'task';
    }

    protected function sourceIdColumn(): string
    {
        return 'task_id';
    }

    protected function targetTable(): string
    {
        return 'task';
    }

    /** ：全新安装的出厂任务（`V10FactorySeed`）。 */
    protected function factorySeedTable(): string
    {
        return 'task';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'          => (int) $row['task_id'],
            'name'        => mb_substr((string) $row['task_name'], 0, 100),
            'type'        => (int) $row['task_type'],
            'action'      => mb_substr((string) $row['task_action'], 0, 50),
            'icon'        => mb_substr((string) $row['task_icon'], 0, 255),
            'description' => mb_substr((string) $row['task_desc'], 0, 255),
            'points'      => (int) $row['task_points'],
            'target'      => (int) $row['task_target'],
            'sort'        => (int) $row['task_sort'],
            'status'      => (int) $row['task_status'],
            'created_at'  => Convert::unixToDatetime((int) $row['task_time_add']),
            'updated_at'  => Convert::unixToDatetime((int) $row['task_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'type'        => (int) $row['type'],
            'action'      => (string) $row['action'],
            'icon'        => (string) $row['icon'],
            'description' => (string) $row['description'],
            'points'      => (int) $row['points'],
            'target'      => (int) $row['target'],
            'sort'        => (int) $row['sort'],
            'status'      => (int) $row['status'],
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at'  => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
