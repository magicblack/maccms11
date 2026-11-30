<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/cash/apply` 请求体校验（阶段 11「会员变现」计划任务包
 * 11E「积分商城 + 提现」）。`points` 与 `config.cash.cash_min` 的比较、
 * `config.cash.cash_status` 总开关判定均在 `CashService::apply()`，
 * 本类只做形状校验。
 */
final class CashApplyValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        // `points` 与 `money`（元）二选一，「恰好给一个」在 Controller 判。
        'points'     => 'integer|egt:1',
        'money'      => 'regex:/^\d{1,10}(\.\d{1,2})?$/|gt:0',
        'bank_name'  => 'require|string|max:60',
        'bank_no'    => 'require|string|max:30',
        'payee_name' => 'require|string|max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'points.egt'         => 'points 必须大于 0',
        'money.regex'        => 'money 必须是最多两位小数的金额',
        'money.gt'           => 'money 必须大于 0',
        'bank_name.require'  => 'bank_name 不能为空',
        'bank_name.max'      => 'bank_name 长度不能超过 60',
        'bank_no.require'    => 'bank_no 不能为空',
        'bank_no.max'        => 'bank_no 长度不能超过 30',
        'payee_name.require' => 'payee_name 不能为空',
        'payee_name.max'     => 'payee_name 长度不能超过 30',
    ];
}
