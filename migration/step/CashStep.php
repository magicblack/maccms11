<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_cash` → `cash`。保留 `cash_id`；状态 0/1 原样（v10 驳回是删行，`Cash.php:134`）；`audited_by` 落 0
 * （v10 无此列）。待审核（0）的提现在 v10 已把积分转进 `user_points_froze`（`Cash.php:107-108`），`UserStep` 原样迁 `points_froze`，
 * 所以迁入后审核通过能正常从冻结里核销（`PointsLedgerService::settleFrozen()`）。
 */
final class CashStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'cash';
    }

    protected function sourceTable(): string
    {
        return 'cash';
    }

    protected function sourceIdColumn(): string
    {
        return 'cash_id';
    }

    protected function targetTable(): string
    {
        return 'cash';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['cash_id'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['cash_status'],
            'points'     => (int) $row['cash_points'],
            'money'      => number_format((float) $row['cash_money'], 2, '.', ''),
            'bank_name'  => mb_substr((string) $row['cash_bank_name'], 0, 60),
            'bank_no'    => mb_substr((string) $row['cash_bank_no'], 0, 30),
            'payee_name' => mb_substr((string) $row['cash_payee_name'], 0, 30),
            'audited_at' => Convert::unixToDatetime((int) $row['cash_time_audit']),
            'audited_by' => 0,
            'created_at' => Convert::unixToDatetime((int) $row['cash_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['status'],
            'points'     => (int) $row['points'],
            'money'      => number_format((float) $row['money'], 2, '.', ''),
            'bank_name'  => (string) $row['bank_name'],
            'bank_no'    => (string) $row['bank_no'],
            'payee_name' => (string) $row['payee_name'],
            'audited_at' => $row['audited_at'] === null ? null : (string) $row['audited_at'],
            'audited_by' => (int) $row['audited_by'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
