<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_sign_milestone_log` → `sign_milestone_log`。v11 把 v10 唯一键 `(user_id, milestone_id)` 提为主键
 * （领取靠主键防重，`SignInService.php:32-35,253`），`log_id` 不迁。里程碑或会员不存在的行照迁（v10 删里程碑不删领取记录，
 * 同 plog 口径）——迁入后同一会员不会再领同一里程碑，与 v10 一致。
 */
final class SignMilestoneLogStep extends PairKeyedCopyStep
{
    public function name(): string
    {
        return 'sign_milestone_log';
    }

    protected function sourceTable(): string
    {
        return 'sign_milestone_log';
    }

    protected function sourceKeyColumns(): array
    {
        return ['user_id', 'milestone_id'];
    }

    protected function targetTable(): string
    {
        return 'sign_milestone_log';
    }

    protected function targetKeyColumns(): array
    {
        return ['user_id', 'milestone_id'];
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'user_id'      => (int) $row['user_id'],
            'milestone_id' => (int) $row['milestone_id'],
            'days'         => (int) $row['milestone_days'],
            'points'       => (int) $row['log_points'],
            'created_at'   => Convert::unixToDatetime((int) $row['log_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'user_id'      => (int) $row['user_id'],
            'milestone_id' => (int) $row['milestone_id'],
            'days'         => (int) $row['days'],
            'points'       => (int) $row['points'],
            'created_at'   => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
