<?php

declare(strict_types=1);

use think\migration\Migrator;

final class AddCreatedIndexToUserAccessLog extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('user_access_log')) {
            return;
        }
        $table = $this->table('user_access_log');
        if (!$table->hasIndexByName('idx_created')) {
            $table->addIndex(['created_at'], ['name' => 'idx_created'])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('user_access_log')) {
            return;
        }
        $table = $this->table('user_access_log');
        if ($table->hasIndexByName('idx_created')) {
            $table->removeIndexByName('idx_created')->update();
        }
    }
}
