<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_user_access_log` → `user_access_log`。保留 `log_id`；`log_*` 去前缀，`log_ip_long`（v11 已取消的冗余列）
 * 丢弃，`log_time` 转 `created_at`。会员已删除或 `user_id=0` 的行照迁（v10 同样保留，后台关联研判要用）。保留期与匿名化由 v11
 * `UserAccessLogPruneService` 按 `UserAccessConfigStep` 迁入的天数继续执行，与 v10 一致。
 */
final class UserAccessLogStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'user_access_log';
    }

    protected function sourceTable(): string
    {
        return 'user_access_log';
    }

    protected function sourceIdColumn(): string
    {
        return 'log_id';
    }

    protected function targetTable(): string
    {
        return 'user_access_log';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['log_id'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'action'     => (string) $row['log_action'],
            'mid'        => (int) $row['log_mid'],
            'rid'        => (int) $row['log_rid'],
            'ip'         => (string) $row['log_ip'],
            'ua'         => (string) $row['log_ua'],
            'ua_hash'    => (string) $row['log_ua_hash'],
            'device'     => (string) $row['log_device'],
            'os'         => (string) $row['log_os'],
            'browser'    => (string) $row['log_browser'],
            'path'       => (string) $row['log_path'],
            'anonymized' => (int) $row['log_anonymized'],
            'created_at' => Convert::unixToDatetime((int) $row['log_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'action'     => (string) $row['action'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'ip'         => (string) $row['ip'],
            'ua'         => (string) $row['ua'],
            'ua_hash'    => (string) $row['ua_hash'],
            'device'     => (string) $row['device'],
            'os'         => (string) $row['os'],
            'browser'    => (string) $row['browser'],
            'path'       => (string) $row['path'],
            'anonymized' => (int) $row['anonymized'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
