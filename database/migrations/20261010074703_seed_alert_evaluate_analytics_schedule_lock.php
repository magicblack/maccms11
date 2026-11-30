<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`ScheduleRegistry` 新增 `alert_evaluate_analytics` key，`schedule_lock` 需要同步一行。
 * 写法与理由完全照抄 `20260924000802_seed_custom_schedule_dispatch_schedule_lock.php`：
 * `up()` 必须做存在性检查（从零跑全部迁移时 `20260918001301` 会按注册表自己种上），`down()` 无条件 `DELETE`。
 */
final class SeedAlertEvaluateAnalyticsScheduleLock extends Migrator
{
    private const SCHEDULE_KEY = 'alert_evaluate_analytics';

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
