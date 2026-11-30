<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_coupon_user` → `coupon_user`。保留 `coupon_user_id`；`seq` 落 1（v10 唯一键 `(coupon_id,user_id)` 保证不冲突，
 * v11 唯一键是 `(coupon_id,user_id,seq)`）。状态 0/1 原样（v11 的 2=过期 v10 不写）。排在 `coupon` 之后。
 */
final class CouponUserStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'coupon_user';
    }

    protected function sourceTable(): string
    {
        return 'coupon_user';
    }

    protected function sourceIdColumn(): string
    {
        return 'coupon_user_id';
    }

    protected function targetTable(): string
    {
        return 'coupon_user';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['coupon_user_id'],
            'coupon_id'  => (int) $row['coupon_id'],
            'user_id'    => (int) $row['user_id'],
            'seq'        => 1,
            'status'     => (int) $row['coupon_user_status'],
            'order_id'   => (int) $row['order_id'],
            'order_code' => mb_substr((string) $row['order_code'], 0, 30),
            'used_at'    => Convert::unixToDatetime((int) $row['coupon_user_use_time']),
            'created_at' => Convert::unixToDatetime((int) $row['coupon_user_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'coupon_id'  => (int) $row['coupon_id'],
            'user_id'    => (int) $row['user_id'],
            'seq'        => (int) $row['seq'],
            'status'     => (int) $row['status'],
            'order_id'   => (int) $row['order_id'],
            'order_code' => (string) $row['order_code'],
            'used_at'    => $row['used_at']    === null ? null : (string) $row['used_at'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
