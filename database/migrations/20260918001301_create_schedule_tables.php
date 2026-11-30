<?php

declare(strict_types=1);

use app\common\service\schedule\ScheduleRegistry;
use think\migration\Migrator;

/**
 * 阶段 12「后台管理全集」计划任务包 12F「定时任务管理」：新建两张表。
 *
 * - `schedule_run`：手动触发的执行历史（取舍 2：scheduler 的常规调度不落
 *   本表，只记录 `POST /admin/schedules/{key}/run` 触发的记录，详见
 *   `docs/contracts/admin-schedules.md`「执行记录谁来写」一节）。
 * - `schedule_lock`：并发触发保护用的锁行，按 `ScheduleRegistry::keys()`
 *   逐一播种一行（`status` 恒以 `idle` 起步）。`trigger()` 用
 *   `SELECT ... FOR UPDATE` 锁这一行再判断是否已有 running 记录，写法照抄
 *   `CollectRunService::start()` 「先锁父行再查 active run」的既有范式
 *   （见该类文档），比对
 *   `docs/contracts/conventions.md` 第 8 节「条件更新」范式在"新插入一行"
 *   场景下的等价写法。
 *
 * 用 `up()`/`down()` 而非 `change()`：需要在建表后播种 `schedule_lock`
 * 初始行，`change()` 内的 `insert()` 不会被 phinx 自动逆向（同
 * `20260913000002_seed_default_user_groups.php` 的既定写法）。两张表都是
 * 本迁移新增、此前不存在，`down()` 直接整表删除即可，不需要
 * `SeedDefaultUserGroups::down()` 那种"比对内容是否被改过"的保护
 * （那是因为该迁移播种进一张迁移之外还会被其它请求持续写入的既有表；
 * 本迁移的两张表随迁移一起创建，回滚等于撤销本迁移的全部效果）。
 */
final class CreateScheduleTables extends Migrator
{
    public function up(): void
    {
        $this->table('schedule_run', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '定时任务手动触发的执行历史'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '执行记录 ID'])
            ->addColumn('schedule_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '任务 key -> ScheduleRegistry 登记的 key'])
            ->addColumn('trigger_type', 'string', ['limit' => 16, 'null' => false, 'default' => 'manual', 'comment' => '触发方式 manual=后台手动触发 scheduled=scheduler 定时触发（本包只写 manual，见类文档取舍）'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'running', 'comment' => '执行状态 running/success/failed'])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '触发的管理员 -> admin.id，scheduled 触发恒为 null'])
            ->addColumn('started_at', 'datetime', ['null' => false, 'comment' => '开始时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间，running 状态下为 null'])
            ->addColumn('output', 'text', ['null' => true, 'default' => null, 'comment' => '命令输出摘要或错误信息'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['schedule_key', 'id'], ['name' => 'idx_key_id'])
            ->create();

        $this->table('schedule_lock', ['id' => false, 'primary_key' => 'schedule_key', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '定时任务并发触发锁（每个注册表 key 一行）'])
            ->addColumn('schedule_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '任务 key -> ScheduleRegistry 登记的 key'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'idle', 'comment' => '锁状态 idle/running'])
            ->addColumn('current_run_id', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '当前 running 时对应的 schedule_run.id'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->create();

        $now = date('Y-m-d H:i:s');
        foreach (ScheduleRegistry::keys() as $key) {
            $this->table('schedule_lock')->insert([
                'schedule_key'   => $key,
                'status'         => 'idle',
                'current_run_id' => null,
                'updated_at'     => $now,
            ])->saveData();
        }
    }

    public function down(): void
    {
        $this->table('schedule_lock')->drop()->save();
        $this->table('schedule_run')->drop()->save();
    }
}
