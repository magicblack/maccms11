<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/trade/orders` 请求体形状校验（阶段 11「会员变现」计划任务包
 * 11C「储值订单 + 支付方式 + 卡密」）。最低充值额（`config.pay.min`）在
 * `app\common\service\trade\OrderService::createOrder()` 里判断（运行时
 * 可调配置，Validate 层校验不到）。
 *
 * `coupon_id`（阶段 11 任务包 11D「优惠券 + 秒杀」新增，可选）：使用当前
 * 会员已领取的某张优惠券抵扣本次充值金额，适用范围/是否已用过等业务
 * 规则在 `app\common\service\coupon\CouponService::priceRechargeOrder()`。
 *
 * `pay_type`（阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工新增，
 * 可选）：当前驱动的子渠道（如 Codepay/Epay/Zhapay 的支付宝/微信/QQ、
 * Jeepay 的 wayCode）。这里只校验形状（非空字符串、长度上限），
 * "是否在该驱动 `config.pay.*` 允许列表内"是运行时可调配置，同
 * `config.pay.min` 一样校验不到，在
 * `OrderService::createOrder()`/`assertPayTypeAllowed()` 里判断。
 *
 * `payment`（「用户自选支付通道照 v10」新增，可选）：支付通道，v10 `gopay` 的同名参数。形状只校验
 * 字符串与长度上限；通道是否已实现且已配置由 `OrderService::createOrder()` 判断。
 */
final class TradeCreateOrderValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'amount'    => 'require|integer|egt:1',
        'coupon_id' => 'integer|egt:1',
        'pay_type'  => 'string|max:32',
        'payment'   => 'string|max:30',
    ];

    /** @var array<string, string> */
    protected $message = [
        'amount.require'  => 'amount 不能为空',
        'amount.integer'  => 'amount 必须是整数',
        'amount.egt'      => 'amount 不能小于 1',
        'coupon_id.egt'   => 'coupon_id 不能小于 1',
        'pay_type.string' => 'pay_type 必须是字符串',
        'pay_type.max'    => 'pay_type 长度不能超过 32',
        'payment.string'  => 'payment 必须是字符串',
        'payment.max'     => 'payment 长度不能超过 30',
    ];
}
