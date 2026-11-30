<?php

declare(strict_types=1);

use think\migration\Migrator;

final class SeedTemplatePruneVersionsScheduleLock extends Migrator
{
    public function up(): void
    {
        if ($this->fetchRow("SELECT schedule_key FROM schedule_lock WHERE schedule_key = 'template_prune_versions'") !== false) {
            return;
        }
        $this->table('schedule_lock')->insert([
            'schedule_key'   => 'template_prune_versions',
            'status'         => 'idle',
            'current_run_id' => null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM schedule_lock WHERE schedule_key = 'template_prune_versions'");
    }
}
