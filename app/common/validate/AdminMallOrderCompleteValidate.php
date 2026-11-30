<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/mall/orders/{id}/complete` 请求体校验（阶段 11「会员
 * 变现」计划任务包 11E「积分商城 + 提现」）。`delivery` 是站长线下处理
 * 实物发货后留档的收件/物流信息，形状不固定，只要求是对象/数组。
 */
final class AdminMallOrderCompleteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'delivery' => 'array',
    ];

    /** @var array<string, string> */
    protected $message = [
        'delivery.array' => 'delivery 必须是对象/数组',
    ];
}
