<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/stat-pv` 查询参数形状校验。`from`/`to` 的
 * "必须成对出现且区间不超过上限"这类跨字段规则放在
 * `app\common\service\StatPvAdminService::adminList()`（同
 * `AccessLogAdminListValidate`/`AdminUserRecordsListValidate` 既定分工：
 * 跨字段校验放 Service，不放静态 Validate）。
 */
final class AdminStatPvListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'from'       => 'date',
        'to'         => 'date',
        'user_id'    => 'strict_uint',
        'visitor_id' => 'max:64',
        'route'      => 'max:255',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'from.date'           => 'from 必须是合法日期',
        'to.date'             => 'to 必须是合法日期',
        'user_id.strict_uint' => 'user_id 必须是非负整数',
        'visitor_id.max'      => 'visitor_id 长度不能超过 64',
        'route.max'           => 'route 长度不能超过 255',
        'page.integer'        => 'page 必须是整数',
        'page.egt'            => 'page 不能小于 1',
        'per_page.integer'    => 'per_page 必须是整数',
        'per_page.between'    => 'per_page 必须在 1 到 100 之间',
    ];
}
