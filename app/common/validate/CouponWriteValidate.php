<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 后台优惠券创建/更新入参校验（阶段 11「会员变现」计划任务包 11D
 * 「优惠券 + 秒杀」）。PUT 语义为整体替换；`type`/`value`/`scene`/
 * `target` 的交叉业务规则（如折扣率必须落在 0~1 之间）在
 * `app\common\service\coupon\CouponService::assertBusinessRules()`。
 *
 * `scene=vip`（阶段 19W「后台运营补齐（二）」计划返工第 2 项，原先
 * 只放开在 `CouponListValidate` 的列表筛选里，创建/更新一直拒绝，
 * 协调方裁定必须放开并接入真实的会员组购买抵扣，见
 * `app\common\service\trade\GroupUpgradeService::upgrade()`）：`vip`
 * 场景下 `target` 解释为 `{"groups": [...], "longs": [...]}`（分别对应
 * v10 `coupon_target` 的 `groups`/`longs` 两个键，照抄 v10
 * `Coupon::calculateOrderPrice()` 的目标匹配语义），两个键都可省略/
 * 为空数组表示"不限"，形状校验在
 * `CouponService::assertBusinessRules()`。
 */
final class CouponWriteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'name'      => 'require|string|max:100',
        'type'      => 'require|string|in:amount,discount',
        'value'     => 'require|float|gt:0',
        'min_price' => 'float|egt:0',
        'scene'     => 'string|in:all,recharge,vip',
        'target'    => 'array',
        'total'     => 'integer|egt:0',
        'per_user'  => 'integer|egt:1',
        'start_at'  => 'date',
        'end_at'    => 'date',
        'status'    => 'integer|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'  => 'name 不能为空',
        'name.max'      => 'name 长度不能超过 100',
        'type.require'  => 'type 不能为空',
        'type.in'       => 'type 只能是 amount 或 discount',
        'value.require' => 'value 不能为空',
        'value.gt'      => 'value 必须大于 0',
        'min_price.egt' => 'min_price 不能为负数',
        'scene.in'      => 'scene 只能是 all、recharge 或 vip',
        'target.array'  => 'target 必须是数组',
        'total.egt'     => 'total 不能为负数',
        'per_user.egt'  => 'per_user 不能小于 1',
        'start_at.date' => 'start_at 必须是合法日期时间',
        'end_at.date'   => 'end_at 必须是合法日期时间',
        'status.in'     => 'status 只能是 0 或 1',
    ];
}
