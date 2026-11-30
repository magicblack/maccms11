<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/task-logs` 查询参数形状校验（阶段 18「部署编排」计划任务包
 * 18S，前端缺口 #2）。`from`/`to` 的"必须成对出现且区间不超过上限"这类
 * 跨字段规则放在 `app\common\service\task\TaskService::adminListLogs()`
 * （同 `AccessLogAdminListValidate`/`MailLogAdminListValidate` 既定分工：
 * 跨字段校验放 Service，不放静态 Validate）。
 */
final class AdminTaskLogsListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'user_id'  => 'strict_uint',
        'task_id'  => 'strict_uint',
        'status'   => 'integer|in:0,1,2',
        'from'     => 'date',
        'to'       => 'date',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.strict_uint' => 'user_id 必须是非负整数',
        'task_id.strict_uint' => 'task_id 必须是非负整数',
        'status.integer'      => 'status 必须是整数',
        'status.in'           => 'status 取值只能是 0、1 或 2',
        'from.date'           => 'from 必须是合法日期',
        'to.date'             => 'to 必须是合法日期',
        'page.integer'        => 'page 必须是整数',
        'page.egt'            => 'page 不能小于 1',
        'per_page.integer'    => 'per_page 必须是整数',
        'per_page.between'    => 'per_page 必须在 1 到 100 之间',
    ];
}
