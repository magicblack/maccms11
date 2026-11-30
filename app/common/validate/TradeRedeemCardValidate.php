<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/trade/cards/redeem` 请求体形状校验（阶段 11「会员变现」计划
 * 任务包 11C）。
 */
final class TradeRedeemCardValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'no'       => 'require|string|max:32',
        'password' => 'require|string|max:64',
    ];

    /** @var array<string, string> */
    protected $message = [
        'no.require'       => 'no 不能为空',
        'no.string'        => 'no 必须是字符串',
        'no.max'           => 'no 长度不能超过 32',
        'password.require' => 'password 不能为空',
        'password.string'  => 'password 必须是字符串',
        'password.max'     => 'password 长度不能超过 64',
    ];
}
