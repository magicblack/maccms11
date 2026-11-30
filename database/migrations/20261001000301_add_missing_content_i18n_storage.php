<?php

declare(strict_types=1);

use think\migration\Migrator;

final class AddMissingContentI18nStorage extends Migrator
{
    public function up(): void
    {
        $type = $this->table('type_i18n');
        if (!$type->hasColumn('extend')) {
            $type->addColumn('extend', 'json', ['null' => true, 'default' => null, 'comment' => '分类扩展译文'])->update();
        }
        if ($this->hasTable('task_i18n')) {
            return;
        }
        $this->table('task_i18n', ['id' => false, 'primary_key' => ['task_id', 'lang'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '任务译文'])
            ->addColumn('task_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false, 'default' => ''])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'manual'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])->create();
    }

    public function down(): void
    {
        if ($this->hasTable('task_i18n')) {
            $this->table('task_i18n')->drop()->save();
        }
        $type = $this->table('type_i18n');
        if ($type->hasColumn('extend')) {
            $type->removeColumn('extend')->update();
        }
    }
}
