<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_user_pm` → `user_pm`。保留 `pm_id`；已读与状态原样。
 *
 * 正文解转义：v10 入库前过 `mac_filter_xss()`（`common/model/UserPm.php:90`，普通文本是 `htmlspecialchars(strip_tags(x), ENT_QUOTES)`），
 * v11 存过滤后的原文（`PmService.php:101`），理由同 {@see DanmakuStep}。`deleted_by_from`/`deleted_by_to` 是 v11 新增的单方删除标记，
 * v10 没有：迁移不写、落默认 0，也不参与哈希——迁移后会员自己删私信不会让重跑误报 `target_modified`。
 */
final class UserPmStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'user_pm';
    }

    protected function sourceTable(): string
    {
        return 'user_pm';
    }

    protected function sourceIdColumn(): string
    {
        return 'pm_id';
    }

    protected function targetTable(): string
    {
        return 'user_pm';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['pm_id'],
            'from_uid'   => (int) $row['from_uid'],
            'to_uid'     => (int) $row['to_uid'],
            'content'    => mb_substr(htmlspecialchars_decode((string) $row['pm_content'], ENT_QUOTES), 0, 500),
            'ip'         => Convert::ipToString((int) $row['pm_ip']),
            'is_read'    => (int) $row['pm_read'],
            'status'     => (int) $row['pm_status'],
            'created_at' => Convert::unixToDatetime((int) $row['pm_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'from_uid'   => (int) $row['from_uid'],
            'to_uid'     => (int) $row['to_uid'],
            'content'    => (string) $row['content'],
            'ip'         => (string) $row['ip'],
            'is_read'    => (int) $row['is_read'],
            'status'     => (int) $row['status'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
