<?php

declare(strict_types=1);

namespace app\common\exception;

use RuntimeException;

/**
 * 储值订单用券失败（阶段 19L 批次七 G3）：携带 v10 `Coupon::calculateOrderPrice()` /
 * `CouponUser::reserveForOrder()` 的数字码与原因，供 v10 兼容入口原样输出 `code`/`msg`，
 * 原生入口则按 {@see self::reason()} 映射成既有的 `coupon_not_found`/`coupon_already_used`/
 * `coupon_not_applicable`。
 */
final class CouponPricingException extends RuntimeException
{
    /**
     * @param string $reason not_yours / used / reserved / offline / not_started / expired /
     *                       scene_mismatch / target_mismatch / min_price / zero
     */
    public function __construct(private readonly int $v10Code, string $v10Message, private readonly string $reason)
    {
        parent::__construct($v10Message);
    }

    public function v10Code(): int
    {
        return $this->v10Code;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
