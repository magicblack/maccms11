<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_gbook` → `gbook`。保留 `gbook_id`；正文与回复原样（v10 与 v11 同一存储口径，`GbookService.php:29-33`）；
 * `rid` 照搬（v10 后台 0=留言、>0=报错，`admin/controller/Gbook.php:22-27`，v11 的分区取值直接对应）。
 *
 * `report` 是 v11 新增列（`20260927000101`），迁移不写、落默认 0，也不参与哈希：迁移后站点自己累加的举报数不会让重跑误报
 * `target_modified`。
 */
final class GbookStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'gbook';
    }

    protected function sourceTable(): string
    {
        return 'gbook';
    }

    protected function sourceIdColumn(): string
    {
        return 'gbook_id';
    }

    protected function targetTable(): string
    {
        return 'gbook';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['gbook_id'],
            'rid'        => (int) $row['gbook_rid'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['gbook_status'],
            'name'       => (string) $row['gbook_name'],
            'ip'         => Convert::ipToString((int) $row['gbook_ip']),
            'content'    => (string) $row['gbook_content'],
            'reply'      => (string) $row['gbook_reply'],
            'replied_at' => Convert::unixToDatetime((int) $row['gbook_reply_time']),
            'created_at' => Convert::unixToDatetime((int) $row['gbook_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'rid'        => (int) $row['rid'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['status'],
            'name'       => (string) $row['name'],
            'ip'         => (string) $row['ip'],
            'content'    => (string) $row['content'],
            'reply'      => (string) $row['reply'],
            'replied_at' => $row['replied_at'] === null ? null : (string) $row['replied_at'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
