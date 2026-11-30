<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/user-records` 查询参数形状校验（阶段 18「部署编排」计划
 * 任务包 18S，前端缺口 #3）。对应 v10 会员日志 `ulog`（v11 表名
 * `user_record`），不是 17E 的访问风控日志 `access_log`。`from`/`to` 的
 * "必须成对出现且区间不超过上限"这类跨字段规则放在
 * `app\common\service\UserRecordService::adminList()`（同
 * `AccessLogAdminListValidate` 既定分工：跨字段校验放 Service）。
 */
final class AdminUserRecordsListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'strict_uint',
        'type'     => 'strict_uint',
        'user_id'  => 'strict_uint',
        'from'     => 'date',
        'to'       => 'date',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.strict_uint'     => 'mid 必须是非负整数',
        'type.strict_uint'    => 'type 必须是非负整数',
        'user_id.strict_uint' => 'user_id 必须是非负整数',
        'from.date'           => 'from 必须是合法日期',
        'to.date'             => 'to 必须是合法日期',
        'page.integer'        => 'page 必须是整数',
        'page.egt'            => 'page 不能小于 1',
        'per_page.integer'    => 'per_page 必须是整数',
        'per_page.between'    => 'per_page 必须在 1 到 100 之间',
    ];
}
