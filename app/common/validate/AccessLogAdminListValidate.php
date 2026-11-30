<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/access-logs` 查询参数形状校验（阶段 17「监控与安全」计划
 * 任务包 17E）。`from`/`to` 的"必须成对出现且区间不超过上限"这类跨字段
 * 规则放在 `app\common\service\AccessLogService::adminList()`（同
 * `MailLogAdminListValidate`/`ConfigService::assertCommentConsistent()`
 * 既定分工：跨字段校验放 Service，不放静态 Validate）。
 */
final class AccessLogAdminListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'method'      => 'max:10',
        'status_code' => 'strict_uint|between:100,599',
        'is_admin'    => 'integer|in:0,1',
        'from'        => 'date',
        'to'          => 'date',
        'page'        => 'integer|egt:1',
        'per_page'    => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'method.max'              => 'method 长度不能超过 10',
        'status_code.strict_uint' => 'status_code 必须是整数',
        'status_code.between'     => 'status_code 必须在 100 到 599 之间',
        'is_admin.integer'        => 'is_admin 必须是整数',
        'is_admin.in'             => 'is_admin 取值只能是 0 或 1',
        'from.date'               => 'from 必须是合法日期',
        'to.date'                 => 'to 必须是合法日期',
        'page.integer'            => 'page 必须是整数',
        'page.egt'                => 'page 不能小于 1',
        'per_page.integer'        => 'per_page 必须是整数',
        'per_page.between'        => 'per_page 必须在 1 到 100 之间',
    ];
}
