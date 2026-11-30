<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_seckill` → `seckill`。保留 `seckill_id`，列去前缀原样迁；起止时间 0 → NULL（v11 NULL = 不限，
 * `SeckillService.php:443-453`）。`target_id` 指 `user_group.id`。
 */
final class SeckillStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'seckill';
    }

    protected function sourceTable(): string
    {
        return 'seckill';
    }

    protected function sourceIdColumn(): string
    {
        return 'seckill_id';
    }

    protected function targetTable(): string
    {
        return 'seckill';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'            => (int) $row['seckill_id'],
            'name'          => mb_substr((string) $row['seckill_name'], 0, 100),
            'target_type'   => (string) $row['seckill_target_type'],
            'target_id'     => (int) $row['seckill_target_id'],
            'target_long'   => (string) $row['seckill_target_long'],
            'origin_points' => (int) $row['seckill_origin_points'],
            'price_points'  => (int) $row['seckill_price_points'],
            'total'         => (int) $row['seckill_total'],
            'sold'          => (int) $row['seckill_sold'],
            'per_user'      => (int) $row['seckill_per_user'],
            'start_at'      => Convert::unixToDatetime((int) $row['seckill_start_time']),
            'end_at'        => Convert::unixToDatetime((int) $row['seckill_end_time']),
            'status'        => (int) $row['seckill_status'],
            'created_at'    => Convert::unixToDatetime((int) $row['seckill_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        $out = [];
        foreach (['id', 'target_id', 'origin_points', 'price_points', 'total', 'sold', 'per_user', 'status'] as $col) {
            $out[$col] = (int) $row[$col];
        }
        foreach (['name', 'target_type', 'target_long'] as $col) {
            $out[$col] = (string) $row[$col];
        }
        foreach (['start_at', 'end_at', 'created_at'] as $col) {
            $out[$col] = $row[$col] === null ? null : (string) $row[$col];
        }

        return $out;
    }
}
