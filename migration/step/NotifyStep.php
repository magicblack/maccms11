<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\notify\NotifyLink;
use app\common\service\notify\NotifyTypeRegistry;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;

/**
 * `mac_notify` → `notify`。保留 `notify_id`；`user_id=0` 是全站广播，原样。
 *
 * `notify_type` 按 v11 前台 Tab 别名映射（`NotifyTypeRegistry::LIST_ALIASES`，对齐 v10 消息中心 Tab，`common/model/Notify.php:186`）：
 * 别名表里有非空映射的取第一项，迁移后同一个 Tab 下仍能看到（`order` → `trade.order`，）；其余（后台自填的类型）
 * 保留原值并记 info，不筛选类型时照常列出。直接写表，不走 `NotifyService::send()`（那条路校验登记类型并推 SSE/邮件副本）。
 *
 * `notify_link` 不在 v10 广播链接白名单内（{@see NotifyLink}，：v10 后台写入有白名单，但白名单之前写入的、
 * 业务代码或直接改库写入的存量值没有）→ 置空并记 warn。合规的值原样搬（v10 写入时已经过 `mac_filter_xss`，不再过一遍）。
 */
final class NotifyStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'notify';
    }

    protected function sourceTable(): string
    {
        return 'notify';
    }

    protected function sourceIdColumn(): string
    {
        return 'notify_id';
    }

    protected function targetTable(): string
    {
        return 'notify';
    }

    protected function transform(array $row, Report $report): array
    {
        $id   = (int) $row['notify_id'];
        $type = (string) $row['notify_type'];
        $to   = NotifyTypeRegistry::LIST_ALIASES[$type][0] ?? null;
        if ($to === null && !NotifyTypeRegistry::isRegistered($type)) {
            $report->info($this->name(), ReportCode::NOTIFY_TYPE_UNMAPPED, 'mac_notify', $id, "notify_type={$type} 在 v11 没有对应的登记类型，保留原值（不筛选类型时照常列出）");
        }

        $link = (string) $row['notify_link'];
        if (!NotifyLink::isAllowed($link)) {
            $report->warn($this->name(), ReportCode::NOTIFY_LINK_DROPPED, 'mac_notify', $id, 'notify_link 不在白名单内（只允许站内 / 开头路径与 http(s)），已置空');
            $link = '';
        }

        return [
            'id'         => $id,
            'user_id'    => (int) $row['user_id'],
            'type'       => $to ?? $type,
            'title'      => (string) $row['notify_title'],
            'content'    => $row['notify_content'] === null ? null : (string) $row['notify_content'],
            'is_read'    => (int) $row['notify_read'],
            'link'       => $link,
            'created_at' => Convert::unixToDatetime((int) $row['notify_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'type'       => (string) $row['type'],
            'title'      => (string) $row['title'],
            'content'    => $row['content'] === null ? null : (string) $row['content'],
            'is_read'    => (int) $row['is_read'],
            'link'       => (string) $row['link'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
