<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 站长自定义定时任务（阶段 19「自定义定时任务」，对齐
 *  第 3 节 + 「验收方
 * 决定」）：站长在白名单动作类型（`app\common\service\schedule\
 * CustomScheduleActionRegistry`）内自建任意数量的调度实例，弥补 v10
 * `application/extra/timming.php`「同一类动作可按不同参数建多个独立调度
 * 实例」这个 v11 `ScheduleRegistry`（编译期静态注册表）本身不具备的能力。
 *
 * 字段口径见设计文档第 3 节：
 * - `name`：站长自定义任务名，对应 v10 `timming.php` 以 `name` 为数组 key
 *   （天然唯一），本表用唯一索引 `uk_name` 落实。
 * - `param`：JSON，按 `action_type` 对应处理类的 `assertParam()` 校验后
 *   的规范化结构，不接受任意目标 URL 这类自由字段。
 * - `schedule_type=interval` 与 `schedule_type=weekly_hourly` 两种调度
 *   语义互斥，各自专属列（`interval_sec` 与 `weeks`/`hours`）均可空，
 *   由 Service 层保证与 `schedule_type` 匹配（不用数据库层 CHECK 约束，
 *   同本仓库既有做法——`ext_sync_job` 等同样只在应用层校验字段组合）。
 * - `last_run_at`：语义同 v10 `runtime`——写在**认领/派发之前**，不是
 *   执行完成之后（见 `CustomScheduleDispatchDue`/`CustomScheduleTaskService::
 *   runNow()`）。
 * - `next_run_at` 兼作乐观并发保护的版本字段（设计第 6 节）：分发器/立即
 *   执行都用 `WHERE id=? AND next_run_at=<读到的原值>` 认领，未生效即视为
 *   已被并发抢先。索引 `idx_due` 供分发器按 `status=1 AND next_run_at<=now()`
 *   扫描。
 *
 * 不新增独立执行历史表（设计第 13 节「范围外」）：只保留
 * `last_run_at`/`last_status`/`last_error` 三个"最近一次"字段，与 v10
 * 只留一个 `runtime` 时间戳对齐。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateCustomScheduleTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('custom_schedule_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '站长自定义定时任务（阶段19）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('name', 'string', ['limit' => 64, 'null' => false, 'comment' => '站长自定义任务名（唯一，对应 v10 timming.php 的 name）'])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '备注（对应 v10 des）'])
            ->addColumn('action_type', 'string', ['limit' => 32, 'null' => false, 'comment' => '白名单动作类型 key，见 CustomScheduleActionRegistry'])
            ->addColumn('param', 'json', ['null' => false, 'comment' => '该 action_type 专属参数，经对应处理类 assertParam() 校验规范化后落库'])
            ->addColumn('schedule_type', 'string', ['limit' => 16, 'null' => false, 'comment' => 'interval（固定间隔）或 weekly_hourly（星期+小时，语义照抄 v10 默认粒度）'])
            ->addColumn('interval_sec', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'schedule_type=interval 时必填，60~2592000 秒'])
            ->addColumn('weeks', 'string', ['limit' => 20, 'null' => true, 'default' => null, 'comment' => 'schedule_type=weekly_hourly 时必填，CSV，元素 0-6（0=周日，同 PHP date(\'w\)）'])
            ->addColumn('hours', 'string', ['limit' => 100, 'null' => true, 'default' => null, 'comment' => 'schedule_type=weekly_hourly 时必填，CSV，元素两位数 00-23'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '0=停用 1=启用'])
            ->addColumn('last_run_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次被认领/派发的时间（写在真正执行之前，语义同 v10 runtime）'])
            ->addColumn('last_status', 'string', ['limit' => 16, 'null' => true, 'default' => null, 'comment' => 'null=从未执行/success/failed，队列 Job 执行结束后回写'])
            ->addColumn('last_error', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => '最近一次失败的错误信息，成功时清空为 null'])
            ->addColumn('next_run_at', 'datetime', ['null' => false, 'comment' => '下一次到期时间，兼作乐观并发保护的版本字段'])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => false, 'comment' => '创建该任务的管理员 id'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['name'], ['name' => 'uk_name', 'unique' => true])
            ->addIndex(['status', 'next_run_at'], ['name' => 'idx_due'])
            ->addIndex(['action_type'], ['name' => 'idx_action_type'])
            ->create();
    }
}
