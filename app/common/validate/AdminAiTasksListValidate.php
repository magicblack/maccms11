<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/ai/tasks`查询参数：`status` 为 v10 三态，`page` 从 1 起（每页固定 20，同 v10）。
 */
final class AdminAiTasksListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status' => 'in:pending,done,failed',
        'page'   => 'integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'    => 'status 只能是 pending、done、failed 之一',
        'page.integer' => 'page 必须是整数',
        'page.egt'     => 'page 不能小于 1',
    ];
}
