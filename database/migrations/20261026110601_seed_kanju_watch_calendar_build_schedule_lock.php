<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ScheduleRegistry 新增 kanju_watch_calendar_build；schedule_lock 需同步一行。
 * 写法照抄 seed_alert_evaluate_analytics_schedule_lock：up 做存在性检查，down 无条件 DELETE。
 */
final class SeedKanjuWatchCalendarBuildScheduleLock extends Migrator
{
    private const SCHEDULE_KEY = 'kanju_watch_calendar_build';

    public function up(): void
    {
        $existing = $this->fetchRow(
            "SELECT `schedule_key` FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'",
        );
        if ($existing !== false) {
            return;
        }

        $this->table('schedule_lock')->insert([
            'schedule_key'   => self::SCHEDULE_KEY,
            'status'         => 'idle',
            'current_run_id' => null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'");
    }
}
