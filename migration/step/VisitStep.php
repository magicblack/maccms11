<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_visit` → `visit`。保留 `visit_id` 为 `id`，覆盖保护见 {@see IdKeyedCopyStep}。
 *
 * v10 `common/model/User.php` 的 `visit()` 在下线访问推广链接时写一行：`user_id` 是推广人，`visit_ip` 是访客 IP（`ip2long` 整数），
 * `visit_ly` 是来路（`htmlspecialchars` 过的原文，照迁不反转义——v11 `VisitAdminService` 读的就是这份原文）。
 *
 * 列映射：`user_id`（v10 可为 NULL → 0）、`visit_ip`→`ip`（`long2ip`，0 → 空串）、`visit_ly`→`referer`、`visit_time`→`created_at`（0 → NULL）。
 * 推广人已不存在的行照迁：v10 后台列表（`common/model/Visit.php::listData()`）不过滤这种行。
 */
final class VisitStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'visit';
    }

    protected function sourceTable(): string
    {
        return 'visit';
    }

    protected function sourceIdColumn(): string
    {
        return 'visit_id';
    }

    protected function targetTable(): string
    {
        return 'visit';
    }

    protected function transform(array $row, Report $report): array
    {
        $ip = (int) $row['visit_ip'];

        return [
            'id'         => (int) $row['visit_id'],
            'user_id'    => (int) ($row['user_id'] ?? 0),
            'ip'         => $ip > 0 ? (string) long2ip($ip) : '',
            'referer'    => mb_substr((string) $row['visit_ly'], 0, 255),
            'created_at' => Convert::unixToDatetime((int) $row['visit_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'ip'         => (string) $row['ip'],
            'referer'    => (string) $row['referer'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
