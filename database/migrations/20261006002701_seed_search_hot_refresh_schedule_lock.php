<?php

declare(strict_types=1);

use think\migration\Migrator;

final class SeedSearchHotRefreshScheduleLock extends Migrator
{
    public function up(): void
    {
        if ($this->fetchRow("SELECT schedule_key FROM schedule_lock WHERE schedule_key = 'search_hot_refresh'") !== false) {
            return;
        }
        $this->table('schedule_lock')->insert([
            'schedule_key'   => 'search_hot_refresh',
            'status'         => 'idle',
            'current_run_id' => null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM schedule_lock WHERE schedule_key = 'search_hot_refresh'");
    }
}
