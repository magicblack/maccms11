<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 重复分类清理备份表。
 *
 * 每次清理一行：被删分类行、其译文行、内容/子类/union_ids 的重指向清单，供人工核对与恢复。
 *
 * 可逆、幂等：`up()` 先 hasTable，`down()` 先 hasTable 再 drop。
 */
final class CreateTypeCleanBackupTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('type_clean_backup')) {
            return;
        }

        $this->table('type_clean_backup', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '重复分类清理备份'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '备份 ID'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '操作管理员 ID（软引用）'])
            ->addColumn('deleted_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '删除的分类数'])
            ->addColumn('payload', 'json', ['null' => false, 'comment' => '{types:[被删 type 行],i18n:[被删 type_i18n 行],actions:[{keep_id,delete_ids}],repointed:{content,children,union_ids}}'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '清理时间'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('type_clean_backup')) {
            $this->table('type_clean_backup')->drop()->save();
        }
    }
}
