<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 后台任务创建/更新入参校验（阶段 11「会员变现」计划任务包 11B
 * 「签到 + 任务 + 里程碑」）。PUT 语义为整体替换，`action` 唯一性由
 * `task.uk_action` 唯一索引兜底（`app\common\service\task\TaskService`
 * 捕获 `DuplicateException` 转 422 `task_action_duplicate`）。
 */
final class TaskWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'        => 'require|string|max:100',
        'type'        => 'require|integer|in:1,2',
        'action'      => 'require|string|max:50|regex:/^[a-zA-Z0-9_]+$/',
        'icon'        => 'string|max:255',
        'description' => 'string|max:255',
        'points'      => 'require|integer|egt:0',
        'target'      => 'require|integer|egt:1',
        'sort'        => 'integer',
        'status'      => 'integer|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'    => 'name 不能为空',
        'name.max'        => 'name 长度不能超过 100',
        'type.require'    => 'type 不能为空',
        'type.in'         => 'type 只能是 1（每日）或 2（新手）',
        'action.require'  => 'action 不能为空',
        'action.max'      => 'action 长度不能超过 50',
        'action.regex'    => 'action 只能包含字母、数字、下划线',
        'icon.max'        => 'icon 长度不能超过 255',
        'description.max' => 'description 长度不能超过 255',
        'points.require'  => 'points 不能为空',
        'points.egt'      => 'points 不能为负数',
        'target.require'  => 'target 不能为空',
        'target.egt'      => 'target 不能小于 1',
        'status.in'       => 'status 只能是 0 或 1',
    ];
}
