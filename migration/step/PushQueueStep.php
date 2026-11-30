<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_push_queue` → `push_queue`。保留 `queue_id`；计数、游标与状态原样。
 *
 * `status` 两边取值相同（0 待推送、1 推送中、2 已完成，`common/util/PushDispatcher.php:160-245`）；`last_id` 是已处理到的订阅 id，
 * 订阅由 {@see PushSubscriptionStep} 保留原 id 迁入，游标仍然有效。v10 没推完的批次（0/1）迁入后由 v11 `push:dispatch-due` 续推，
 * 卡在 1 的由它的看门狗复位，与 v10 计划任务续推的结果一致。
 */
final class PushQueueStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'push_queue';
    }

    protected function sourceTable(): string
    {
        return 'push_queue';
    }

    protected function sourceIdColumn(): string
    {
        return 'queue_id';
    }

    protected function targetTable(): string
    {
        return 'push_queue';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['queue_id'],
            'title'      => (string) $row['title'],
            'body'       => (string) $row['body'],
            'url'        => (string) $row['url'],
            'icon'       => (string) $row['icon'],
            'sent'       => (int) $row['sent'],
            'failed'     => (int) $row['failed'],
            'last_id'    => (int) $row['last_id'],
            'status'     => (int) $row['status'],
            'created_at' => Convert::unixToDatetime((int) $row['create_time']),
            'updated_at' => Convert::unixToDatetime((int) $row['update_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'title'      => (string) $row['title'],
            'body'       => (string) $row['body'],
            'url'        => (string) $row['url'],
            'icon'       => (string) $row['icon'],
            'sent'       => (int) $row['sent'],
            'failed'     => (int) $row['failed'],
            'last_id'    => (int) $row['last_id'],
            'status'     => (int) $row['status'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
