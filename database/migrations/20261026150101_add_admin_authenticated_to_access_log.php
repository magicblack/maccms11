<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`access_log.admin_authenticated`——后台 token 校验通过的请求记 1（`AccessLogSampler` / `AccessLogFlusher`），
 * `AnomalyDetector` 的高频访问、4xx 过多、敏感路径检测排除这些行，站长正常使用后台不会把自己所在网段自动封禁。
 *
 * 可逆、幂等：up 判 hasColumn 再加，down 判存在再删（重复执行不报错，见 MigrationRunIssue840Test）。
 */
final class AddAdminAuthenticatedToAccessLog extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('access_log')) {
            return;
        }
        $table = $this->table('access_log');
        if ($table->hasColumn('admin_authenticated')) {
            return;
        }
        $table->addColumn('admin_authenticated', 'boolean', [
            'null'    => false,
            'default' => false,
            'after'   => 'is_admin',
            'comment' => '后台 token 校验通过的请求',
        ])->update();
    }

    public function down(): void
    {
        if (!$this->hasTable('access_log')) {
            return;
        }
        $table = $this->table('access_log');
        if (!$table->hasColumn('admin_authenticated')) {
            return;
        }
        $table->removeColumn('admin_authenticated')->update();
    }
}
