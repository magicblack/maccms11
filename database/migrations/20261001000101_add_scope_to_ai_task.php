<?php

declare(strict_types=1);

use think\migration\Migrator;

final class AddScopeToAiTask extends Migrator
{
    public function up(): void
    {
        $table = $this->table('ai_task');
        if (!$table->hasColumn('scope')) {
            $table->addColumn('scope', 'string', ['limit' => 40, 'null' => false, 'default' => 'ai', 'comment' => '读取 AI 凭据与预算的 config scope'])->update();
        }
        if ($this->fetchRow("SHOW INDEX FROM `ai_task` WHERE Key_name = 'idx_scope'") === false) {
            $this->table('ai_task')->addIndex(['scope'], ['name' => 'idx_scope'])->update();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('ai_task')) {
            $table = $this->table('ai_task');
            if ($table->hasIndex('idx_scope')) {
                $table->removeIndexByName('idx_scope');
            }
            if ($table->hasColumn('scope')) {
                $table->removeColumn('scope');
            }
            $table->update();
        }
    }
}
