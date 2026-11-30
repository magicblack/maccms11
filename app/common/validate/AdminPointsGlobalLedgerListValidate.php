<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/points/ledger`（全站流水只读）查询参数形状校验（阶段 11
 * 「会员变现」计划任务包 11A）。比 `PointsLedgerListValidate` 多一个可选
 * `user_id` 筛选。出现本表之外的查询键由控制器 `array_diff_key()` 拦截
 * 422。
 */
final class AdminPointsGlobalLedgerListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'          => 'integer|gt:0',
        'biz_type'         => 'string|max:50',
        'commission_level' => 'integer|in:1,2,3',
        'start_date'       => 'string|max:32',
        'end_date'         => 'string|max:32',
        'page'             => 'integer|egt:1',
        'per_page'         => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'          => 'user_id 必须是整数',
        'user_id.gt'               => 'user_id 必须大于 0',
        'biz_type.string'          => 'biz_type 必须是字符串',
        'biz_type.max'             => 'biz_type 长度不能超过 50',
        'commission_level.integer' => 'commission_level 必须是整数',
        'commission_level.in'      => 'commission_level 只能是 1、2、3',
        'start_date.string'        => 'start_date 必须是字符串',
        'start_date.max'           => 'start_date 长度不合法',
        'end_date.string'          => 'end_date 必须是字符串',
        'end_date.max'             => 'end_date 长度不合法',
        'page.integer'             => 'page 必须是整数',
        'page.egt'                 => 'page 不能小于 1',
        'per_page.integer'         => 'per_page 必须是整数',
        'per_page.between'         => 'per_page 必须在 1 到 100 之间',
    ];
}
