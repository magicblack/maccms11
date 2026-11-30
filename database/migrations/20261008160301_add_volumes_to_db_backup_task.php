<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：备份照 v10 分卷（`application/common/util/Database.php:46-67`），记录卷数。`object_key` 存第 1 卷，
 * 其余卷键由 `BackupVolumeKeys` 推出；既有行默认 1 卷，`object_key` 仍是原来的单个 `db-backups/{id}.jsonl`。
 * 可逆、幂等。
 */
final class AddVolumesToDbBackupTask extends Migrator
{
    public function up(): void
    {
        $table = $this->table('db_backup_task');
        if (!$table->hasColumn('volumes')) {
            $table->addColumn('volumes', 'integer', ['signed' => false, 'null' => false, 'default' => 1, 'after' => 'object_key', 'comment' => '备份卷数'])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('db_backup_task')) {
            $table = $this->table('db_backup_task');
            if ($table->hasColumn('volumes')) {
                $table->removeColumn('volumes')->update();
            }
        }
    }
}
