<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/mall/orders` 请求体校验（阶段 11「会员变现」计划任务包
 * 11E「积分商城 + 提现」）。
 */
final class MallRedeemValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'goods_id' => 'require|integer|egt:1',
        'quantity' => 'integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'goods_id.require' => 'goods_id 不能为空',
        'goods_id.egt'     => 'goods_id 无效',
        'quantity.egt'     => 'quantity 不能小于 1',
    ];
}
