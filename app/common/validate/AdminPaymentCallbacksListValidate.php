<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/payment-callbacks` 查询参数形状校验（阶段 15「API 平台」
 * 计划任务包 15E）。出现本表之外的查询键由控制器 `array_diff_key()`
 * 拦截 422。
 */
final class AdminPaymentCallbacksListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'driver'     => 'string|max:20',
        'order_code' => 'string|max:30',
        'source'     => 'string|in:gateway,replay',
        'start_date' => 'string|max:32',
        'end_date'   => 'string|max:32',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'driver.max'        => 'driver 长度不能超过 20',
        'order_code.max'    => 'order_code 长度不能超过 30',
        'source.in'         => 'source 只能是 gateway 或 replay',
        'start_date.string' => 'start_date 必须是字符串',
        'start_date.max'    => 'start_date 长度不合法',
        'end_date.string'   => 'end_date 必须是字符串',
        'end_date.max'      => 'end_date 长度不合法',
        'page.egt'          => 'page 不能小于 1',
        'per_page.between'  => 'per_page 必须在 1 到 100 之间',
    ];
}
