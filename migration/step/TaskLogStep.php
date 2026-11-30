<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_task_log` → `task_log`。保留 `log_id`；进度、状态（0 进行中 / 1 待领取 / 2 已领取）、积分原样。
 *
 * 新手任务的哨兵日期不同：v10 固定写 `2000-01-01`（`common/model/TaskLog.php:77,116`），v11 固定查 `1970-01-01`
 * （`TaskService.php:30,103`、`TaskProgressService.php:66`）。照搬的话迁入的新手任务记录 v11 找不到，会新建一行、让会员重复领奖，
 * 所以 `2000-01-01` 换成 `1970-01-01`（v10 只有这一处写这个日期）。换完会撞 `(user_id, task_id, log_date)` 唯一键的情形只有
 * 「源库同一会员同一任务已有 `1970-01-01` 行」，{@see self::sourceCheck()} 预先查出来报 error、整步不写。
 * 任务或会员不存在的行照迁（同 plog 口径）。
 */
final class TaskLogStep extends IdKeyedCopyStep
{
    private const V10_ONBOARDING_DATE = '2000-01-01';
    private const V11_ONBOARDING_DATE = '1970-01-01';

    public function name(): string
    {
        return 'task_log';
    }

    protected function sourceTable(): string
    {
        return 'task_log';
    }

    protected function sourceIdColumn(): string
    {
        return 'log_id';
    }

    protected function targetTable(): string
    {
        return 'task_log';
    }

    protected function sourceCheck(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $existing */
        $existing = $connection->newQuery();
        /** @var array<int, array{user_id: int|string, task_id: int|string}> $taken */
        $taken   = $existing->name('task_log')->where('log_date', self::V11_ONBOARDING_DATE)->field('user_id, task_id')->select()->toArray();
        $clashes = [];
        foreach ($taken as $pair) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            /** @var array<int, int|string> $ids */
            $ids = $query->name('task_log')->where(['user_id' => (int) $pair['user_id'], 'task_id' => (int) $pair['task_id'], 'log_date' => self::V10_ONBOARDING_DATE])->column('log_id');
            foreach ($ids as $id) {
                $clashes[] = ['log_id' => $id];
            }
        }
        foreach ($clashes as $clash) {
            $report->error($this->name(), ReportCode::TASK_LOG_DATE_DUPLICATE, 'mac_task_log', (int) $clash['log_id'], '新手任务日期 2000-01-01 换成 v11 的 1970-01-01 后与同一会员同一任务的另一行撞唯一键，本步骤不写入任何行，请先在源库处理');
        }

        return $clashes === [];
    }

    protected function transform(array $row, Report $report): array
    {
        $date = (string) $row['log_date'];

        return [
            'id'         => (int) $row['log_id'],
            'user_id'    => (int) $row['user_id'],
            'task_id'    => (int) $row['task_id'],
            'action'     => mb_substr((string) $row['task_action'], 0, 50),
            'progress'   => (int) $row['log_progress'],
            'status'     => (int) $row['log_status'],
            'points'     => (int) $row['log_points'],
            'log_date'   => $date === self::V10_ONBOARDING_DATE ? self::V11_ONBOARDING_DATE : $date,
            'claimed_at' => Convert::unixToDatetime((int) $row['log_claim_time']),
            'created_at' => Convert::unixToDatetime((int) $row['log_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'task_id'    => (int) $row['task_id'],
            'action'     => (string) $row['action'],
            'progress'   => (int) $row['progress'],
            'status'     => (int) $row['status'],
            'points'     => (int) $row['points'],
            'log_date'   => (string) $row['log_date'],
            'claimed_at' => $row['claimed_at'] === null ? null : (string) $row['claimed_at'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
