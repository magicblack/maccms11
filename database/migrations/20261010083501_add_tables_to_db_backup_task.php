<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：备份照 v10 `Database::export($ids)` 可以只备份勾选的表。`tables` 存所选表名的 JSON 数组，NULL 表示全部可备份表
 * （既有行与不传 `tables` 的请求都是 NULL，行为同改动前）。可逆、幂等。
 */
final class AddTablesToDbBackupTask extends Migrator
{
    public function up(): void
    {
        $table = $this->table('db_backup_task');
        if (!$table->hasColumn('tables')) {
            $table->addColumn('tables', 'text', ['null' => true, 'default' => null, 'after' => 'type', 'comment' => '只备份这些表（JSON 数组），NULL=全部'])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('db_backup_task')) {
            $table = $this->table('db_backup_task');
            if ($table->hasColumn('tables')) {
                $table->removeColumn('tables')->update();
            }
        }
    }
}
