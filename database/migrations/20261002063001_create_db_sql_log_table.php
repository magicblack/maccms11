<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 后台「执行 SQL 语句」全文审计表。
 *
 * 为什么不用 `admin_audit`：它的 `request_summary` 经 `AuditFieldMasker` 白名单脱敏，`sql` 字段一律记「已省略」，
 * 且值最长 200 字符，满足不了「全文写审计日志」；把 `sql` 加进 `SAFE_FIELDS` 会被截断，还会让全文 SQL 与其它字段同表混放。
 * 所以另建本表，`admin_audit` 里仍会有一行 `Database/sql` 的通用审计，与本表互补。
 *
 * - `statement`（mediumtext）：请求原文逐字节落库，不脱敏、不截断（上限 256 KiB 由 `DatabaseSqlService` 在入口限制）。
 * - `status`：`pending`（已记录、尚未执行或执行中；进程在执行中崩溃时留下的证据）/ `ok` / `failed` / `rejected`（密码错误、命中黑名单、语句为空等被拒绝的尝试）。
 * - `error_message`：只存 MySQL 错误摘要（≤ 300 字符），不存连接凭据。
 * - 只追加：不提供删除端点，`audit:prune` 不覆盖本表，本 issue 不做自动清理。
 *
 * 可逆、幂等：新建表，`change()` 由 Phinx 自动生成对称的 down（删表），不需要 `hasTable()` 判断（同 `20260921000501_create_access_log_table.php` 等既有写法）。
 */
final class CreateDbSqlLogTable extends Migrator
{
    public function change(): void
    {
        $this->table('db_sql_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '后台执行 SQL 语句全文审计'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '日志行 ID'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '管理员 ID（快照时刻）'])
            ->addColumn('admin_username', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '管理员账号快照'])
            ->addColumn('statement', 'text', ['limit' => 16777215, 'null' => false, 'comment' => 'SQL 语句原文，不脱敏不截断'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending', 'comment' => 'pending/ok/failed/rejected'])
            ->addColumn('affected_rows', 'integer', ['null' => true, 'default' => null, 'comment' => '受影响行数；未执行（SELECT 开头）或未成功时为 NULL'])
            ->addColumn('error_code', 'string', ['limit' => 60, 'null' => true, 'default' => null, 'comment' => '失败/拒绝时的 ErrorCode 取值'])
            ->addColumn('error_message', 'string', ['limit' => 300, 'null' => true, 'default' => null, 'comment' => 'MySQL 错误摘要，截断到 300 字符'])
            ->addColumn('ip_truncated', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '截断后来源 IP，不是原始 IP'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '提交时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '执行结束时间'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['admin_id'], ['name' => 'idx_admin_id'])
            ->create();
    }
}
