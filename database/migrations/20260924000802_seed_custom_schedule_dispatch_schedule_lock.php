<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「自定义定时任务」：`ScheduleRegistry` 新增了
 * `custom_schedule_dispatch` key（{@see \app\common\service\schedule\
 * ScheduleRegistry}），而 `schedule_lock` 是阶段 12F 的迁移
 * （`20260918001301_create_schedule_tables.php`）按 `ScheduleRegistry::
 * keys()` 播种的——写法与理由完全照抄
 * `20260918001401_seed_dashboard_schedule_lock.php`：
 *
 * **必须做存在性检查，不能无条件 insert**：`20260918001301` 的 `up()` 在
 * **迁移执行的那一刻**才求值 `ScheduleRegistry::keys()`，任何一次从零开始
 * 跑全部迁移的场景（全新安装、CI、本仓库测试栈）会自己把
 * `custom_schedule_dispatch` 这一行也种上；本迁移如果无条件 `insert()`，
 * 会在这种场景下撞 `schedule_key` 主键唯一索引。
 *
 * `down()` 不做对称的存在性检查，直接无条件 `DELETE`（删除不存在的行不
 * 报错），理由同 `SeedDashboardScheduleLock`。
 */
final class SeedCustomScheduleDispatchScheduleLock extends Migrator
{
    private const SCHEDULE_KEY = 'custom_schedule_dispatch';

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
