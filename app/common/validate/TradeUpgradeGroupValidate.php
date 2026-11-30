<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/trade/groups/upgrade` 请求体形状校验（阶段 11「会员变现」
 * 计划任务包 11C）。`group_id`/`duration` 的定价与合法性由
 * `app\common\service\trade\GroupUpgradeService::upgrade()` 判断。
 *
 * `coupon_id`（可选，阶段 19W「后台运营补齐（二）」计划返工第 2 项）：
 * `scene=vip` 优惠券，适用性/折扣计算在
 * `app\common\service\coupon\CouponService::computeVipDiscount()`，本
 * 校验器只管形状。
 */
final class TradeUpgradeGroupValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'group_id'        => 'require|integer|egt:1',
        'duration'        => 'require|string|in:day,week,month,year',
        'idempotency_key' => 'require|string|max:120',
        'coupon_id'       => 'integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'group_id.require'        => 'group_id 不能为空',
        'group_id.integer'        => 'group_id 必须是整数',
        'group_id.egt'            => 'group_id 不能小于 1',
        'duration.require'        => 'duration 不能为空',
        'duration.in'             => 'duration 只能是 day、week、month 或 year',
        'idempotency_key.require' => 'idempotency_key 不能为空',
        'idempotency_key.string'  => 'idempotency_key 必须是字符串',
        'idempotency_key.max'     => 'idempotency_key 长度不能超过 120',
        'coupon_id.integer'       => 'coupon_id 必须是整数',
        'coupon_id.egt'           => 'coupon_id 不能小于 1',
    ];
}
