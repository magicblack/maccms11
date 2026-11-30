<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`admin_audit` 补 v10 `mac_admin_audit_log` 的 `audit_method`、`audit_uri`、`audit_http_code` 三列。
 *
 * 三列可空：既有行与不经 HTTP 请求写入的行（`admin:create`、`audit:prune`、插件/模板市场审计）没有这三个值。
 * 逐列判断存在性，重复执行不出错；down 只删本迁移加的列。
 */
final class AddMethodUriHttpCodeToAdminAuditTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('admin_audit');
        if (!$table->hasColumn('method')) {
            $table->addColumn('method', 'string', ['limit' => 10, 'null' => true, 'default' => null, 'after' => 'action', 'comment' => 'HTTP 方法（v10 audit_method），非 HTTP 写入为 NULL']);
        }
        if (!$table->hasColumn('uri')) {
            $table->addColumn('uri', 'string', ['limit' => 2048, 'null' => true, 'default' => null, 'after' => 'method', 'comment' => '请求 URI（路径 + 查询串，v10 audit_uri），非 HTTP 写入为 NULL']);
        }
        if (!$table->hasColumn('http_code')) {
            $table->addColumn('http_code', 'smallinteger', ['signed' => false, 'null' => true, 'default' => null, 'after' => 'uri', 'comment' => 'HTTP 状态码（v10 audit_http_code），非 HTTP 写入为 NULL']);
        }
        $table->update();
    }

    public function down(): void
    {
        $table = $this->table('admin_audit');
        foreach (['http_code', 'uri', 'method'] as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }
        $table->update();
    }
}
