<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_notify_read` → `notify_read`。复合主键 `(user_id, notify_id)`；`read_time` → `read_at`。
 *
 * 只迁「对应通知在源库是广播（`user_id=0`）」的行，其余记 warn 跳过：v10 只为广播写已读行（`common/model/Notify.php:245-263`），
 * 而 v11 不筛选类型时按「该会员 notify_read 行数」直接相减算广播未读数（`NotifyService.php:205`），指向定向通知或已删通知的
 * 已读行会把未读数算少。广播判定按通知 id 缓存，每个通知只查一次源库。
 */
final class NotifyReadStep extends PairKeyedCopyStep
{
    /** @var array<int, bool> notify_id => 是否广播 */
    private array $broadcast = [];

    public function name(): string
    {
        return 'notify_read';
    }

    protected function sourceTable(): string
    {
        return 'notify_read';
    }

    protected function sourceKeyColumns(): array
    {
        return ['user_id', 'notify_id'];
    }

    protected function targetTable(): string
    {
        return 'notify_read';
    }

    protected function targetKeyColumns(): array
    {
        return ['user_id', 'notify_id'];
    }

    private function isBroadcast(int $notifyId): bool
    {
        if (!array_key_exists($notifyId, $this->broadcast)) {
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query                      = $connection->newQuery();
            $this->broadcast[$notifyId] = $query->name('notify')->where('notify_id', $notifyId)->where('user_id', 0)->count() > 0;
        }

        return $this->broadcast[$notifyId];
    }

    protected function transform(array $row, Report $report): ?array
    {
        $userId   = (int) $row['user_id'];
        $notifyId = (int) $row['notify_id'];
        if (!$this->isBroadcast($notifyId)) {
            $report->warn($this->name(), ReportCode::NOTIFY_READ_NOT_BROADCAST, 'mac_notify_read', "{$userId}:{$notifyId}", "notify_id={$notifyId} 在源库不是广播通知（或已不存在），v11 只为广播记已读，不迁");

            return null;
        }

        return [
            'user_id'   => $userId,
            'notify_id' => $notifyId,
            'read_at'   => Convert::unixToDatetime((int) $row['read_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'user_id'   => (int) $row['user_id'],
            'notify_id' => (int) $row['notify_id'],
            'read_at'   => $row['read_at'] === null ? null : (string) $row['read_at'],
        ];
    }
}
