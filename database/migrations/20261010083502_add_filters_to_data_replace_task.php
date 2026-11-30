<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：批量替换照 v10 `Database::rep()` 可附加过滤条件（id 范围、分类、附加 WHERE）。`filters` 存提交时的过滤条件 JSON，
 * 执行时按它重建查询；NULL 表示不过滤（既有行同改动前）。可逆、幂等。
 */
final class AddFiltersToDataReplaceTask extends Migrator
{
    public function up(): void
    {
        $table = $this->table('data_replace_task');
        if (!$table->hasColumn('filters')) {
            $table->addColumn('filters', 'text', ['null' => true, 'default' => null, 'after' => 'replace_value', 'comment' => '过滤条件 JSON，NULL=不过滤'])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('data_replace_task')) {
            $table = $this->table('data_replace_task');
            if ($table->hasColumn('filters')) {
                $table->removeColumn('filters')->update();
            }
        }
    }
}
