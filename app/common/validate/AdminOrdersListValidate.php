<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/orders` 查询参数形状校验（阶段 15「API 平台」计划任务包
 * 15E）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截 422。
 */
final class AdminOrdersListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status'     => 'integer|in:0,1,2',
        'pay_type'   => 'string|max:20',
        'user_id'    => 'integer|gt:0',
        'code'       => 'string|max:30',
        'start_date' => 'string|max:32',
        'end_date'   => 'string|max:32',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'         => 'status 只能是 0、1 或 2',
        'pay_type.max'      => 'pay_type 长度不能超过 20',
        'user_id.gt'        => 'user_id 必须大于 0',
        'code.max'          => 'code 长度不能超过 30',
        'start_date.string' => 'start_date 必须是字符串',
        'start_date.max'    => 'start_date 长度不合法',
        'end_date.string'   => 'end_date 必须是字符串',
        'end_date.max'      => 'end_date 长度不合法',
        'page.egt'          => 'page 不能小于 1',
        'per_page.between'  => 'per_page 必须在 1 到 100 之间',
    ];
}
