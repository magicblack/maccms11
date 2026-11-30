<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_sign_log` → `sign_log`。v11 把 v10 唯一键 `(user_id, sign_date)` 提为主键，`sign_id` 不迁。
 *
 * `serial_days` 必须原样：v11 的连签天数完全由 `sign_log` 推算（昨天有行则 +1，`SignInService.php:275-304`，与 v10
 * `SignLog.php:25-27,117-125` 逐字相同），是迁移后连签与里程碑能接着算的唯一来源；user 表上没有冗余计数，不需要回填。
 */
final class SignLogStep extends PairKeyedCopyStep
{
    public function name(): string
    {
        return 'sign_log';
    }

    protected function sourceTable(): string
    {
        return 'sign_log';
    }

    protected function sourceKeyColumns(): array
    {
        return ['user_id', 'sign_date'];
    }

    protected function targetTable(): string
    {
        return 'sign_log';
    }

    protected function targetKeyColumns(): array
    {
        return ['user_id', 'sign_date'];
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'user_id'     => (int) $row['user_id'],
            'sign_date'   => (string) $row['sign_date'],
            'points'      => (int) $row['sign_points'],
            'serial_days' => (int) $row['sign_serial_days'],
            'created_at'  => Convert::unixToDatetime((int) $row['sign_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'user_id'     => (int) $row['user_id'],
            'sign_date'   => (string) $row['sign_date'],
            'points'      => (int) $row['points'],
            'serial_days' => (int) $row['serial_days'],
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
