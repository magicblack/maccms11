<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_seckill_user` → `seckill_user`。保留 `seckill_user_id`；`seq` 落 1（同 `CouponUserStep`）。排在 `seckill` 之后。
 */
final class SeckillUserStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'seckill_user';
    }

    protected function sourceTable(): string
    {
        return 'seckill_user';
    }

    protected function sourceIdColumn(): string
    {
        return 'seckill_user_id';
    }

    protected function targetTable(): string
    {
        return 'seckill_user';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['seckill_user_id'],
            'seckill_id' => (int) $row['seckill_id'],
            'user_id'    => (int) $row['user_id'],
            'seq'        => 1,
            'order_code' => mb_substr((string) $row['order_code'], 0, 30),
            'created_at' => Convert::unixToDatetime((int) $row['seckill_user_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'seckill_id' => (int) $row['seckill_id'],
            'user_id'    => (int) $row['user_id'],
            'seq'        => (int) $row['seq'],
            'order_code' => (string) $row['order_code'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
