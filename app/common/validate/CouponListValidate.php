<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/coupons` 查询参数校验（阶段 18R「列表筛选参数与批量操作」
 * 计划 #18 节，阶段 19W「后台运营补齐（二）」计划补 `validity`/`vip`
 * 场景）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截 422
 * （口径同 `AdminOrdersListValidate`——本表字段少且都是标量，不用
 * `VodListFilter` 那种值对象）。`type` 枚举取值与 `CouponWriteValidate`
 * 一致；`scene` 比 `CouponWriteValidate` 多一个 `vip`——v10
 * `Coupon::index()` 的筛选枚举是 `all`/`recharge`/`vip` 三档，但
 * `coupon.target` 当前只实现 `scene=recharge` 的解释（见
 * `CouponService` 类文档），`vip` 场景本身尚未接入下单侧消费逻辑，
 * 因此只在**列表筛选**里放开这个取值（照 v10 筛选原样收），创建/更新
 * 仍然只接受 `all`/`recharge`（`CouponWriteValidate` 不变），避免建出
 * 一个当前无法生效的场景。
 *
 * `validity`（有效期）：`active` = 未过期（`end_at IS NULL OR end_at >=
 * NOW()`，`start_at` 不参与判定），`expired` = 已过期（`end_at IS NOT
 * NULL AND end_at < NOW()`）——语义与取值边界完全照抄 v10
 * `Coupon::index()` 里 `coupon_end_time=0`（→ `end_at IS NULL`）与
 * `coupon_end_time` 比较 `NOW()` 的写法，`coupon.start_at`/`end_at`
 * 两个可空时间列足以表达（18R 当时判断"没有可精确对应的枚举列"是误判，
 * 本包纠正）。
 */
final class CouponListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status'   => 'integer|in:0,1',
        'scene'    => 'string|in:all,recharge,vip',
        'type'     => 'string|in:amount,discount',
        'validity' => 'string|in:active,expired',
        'wd'       => 'string|max:100',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'        => 'status 只能是 0 或 1',
        'scene.in'         => 'scene 只能是 all、recharge 或 vip',
        'type.in'          => 'type 只能是 amount 或 discount',
        'validity.in'      => 'validity 只能是 active 或 expired',
        'wd.max'           => 'wd 长度不能超过 100',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
