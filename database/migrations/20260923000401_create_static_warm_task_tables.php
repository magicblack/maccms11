<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18「部署编排」计划任务包 18U「静态生成」：新建两张表，写法照抄
 * `20260918001301_create_schedule_tables.php`（`schedule_run`/
 * `schedule_lock` 那一对）的既定范式——状态机表 + 单行并发锁表。
 *
 * - `static_warm_task`：`POST /admin/static/build` 登记的预热任务状态机
 *   （`0=queued 1=running 2=done 3=failed`，同 12D `db_backup_task`/12E
 *   `data_replace_task`/18K-A `integrity_scan` 的既定 status 语义）。
 *   `page_types`/`type_ids` 在登记时快照请求内容（`page_types` 未显式
 *   传时快照的是当时生效的 `config.static.page_types`），任务跑起来后
 *   配置被改也不影响这次任务的范围。
 * - `static_warm_lock`：只有一把锁（不像 `schedule_lock` 按注册表 key
 *   各开一行——预热任务只有一种，不需要按 key 区分），`registerTask()`
 *   `SELECT ... FOR UPDATE` 锁这一行、`status=running` 时拒绝新任务
 *   （422 `static_warm_already_running`），任务结束（成功或失败）后复位
 *   `idle`，与 `ScheduleService::trigger()` 的并发保护同一范式。
 *
 * 用 `up()`/`down()` 播种 `static_warm_lock` 唯一一行（同
 * `CreateScheduleTables` 用 `up()`/`down()` 而非 `change()` 的理由：
 * `change()` 内的 `insert()` 不会被 phinx 自动逆向）。
 */
final class CreateStaticWarmTaskTables extends Migrator
{
    public function up(): void
    {
        $this->table('static_warm_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '静态生成（page_cache 预热）任务状态机'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('requested_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起预热的管理员 ID -> admin.id（审计用途，软引用，不加外键）'])
            ->addColumn('page_types', 'json', ['null' => false, 'comment' => '本次任务覆盖的页型清单（登记时快照，不随后续配置变更漂移）'])
            ->addColumn('type_ids', 'json', ['null' => true, 'default' => null, 'comment' => '可选：仅生成这些目标主键（要求 page_types 恰好一个非 home 元素），为空表示按配置的上限全量遍历该页型'])
            ->addColumn('force_refresh', 'tinyinteger', ['signed' => true, 'null' => false, 'default' => 0, 'comment' => '是否绕过已有缓存强制重新渲染写入'])
            ->addColumn('total_planned', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '本次任务计划处理的目标总数（登记时可算出的才填，跑动过程中不再改变）'])
            ->addColumn('success_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已成功预热的页面数，随任务执行递增，供轮询进度'])
            ->addColumn('failed_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '处理失败的页面数（单个目标渲染失败不影响其余目标）'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '任务整体失败原因（如总开关关闭），单个目标的失败原因不落此列'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();

        $this->table('static_warm_lock', ['id' => false, 'primary_key' => 'lock_key', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '静态生成预热任务并发触发锁（全局唯一一行）'])
            ->addColumn('lock_key', 'string', ['limit' => 32, 'null' => false, 'comment' => '固定值 static_warm，恒一行'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'idle', 'comment' => '锁状态 idle/running'])
            ->addColumn('current_task_id', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '当前 running 时对应的 static_warm_task.id'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->create();

        $this->table('static_warm_lock')->insert([
            'lock_key'        => 'static_warm',
            'status'          => 'idle',
            'current_task_id' => null,
            'updated_at'      => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->table('static_warm_lock')->drop()->save();
        $this->table('static_warm_task')->drop()->save();
    }
}
