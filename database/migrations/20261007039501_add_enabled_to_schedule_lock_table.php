<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `schedule_lock` 新增 `enabled`。
 *
 * 单任务启停状态放在已有的「每个注册表 key 一行」的 `schedule_lock` 上，不新建表：存在数据库里，
 * 多节点读到的是同一份，没有节点本地状态。只有 `ScheduleRegistry` 里声明 `toggleable` 的任务才会读写这一列。
 * 既有行与出厂行默认 1（启用），升级后现行行为不变。
 *
 * **幂等**：`up()`/`down()` 都用 `hasColumn()` 判断，重复执行不报错。
 */
final class AddEnabledToScheduleLockTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('schedule_lock');

        if (!$table->hasColumn('enabled')) {
            $table->addColumn('enabled', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 1,
                'comment' => '是否启用 1=启用 0=停用（仅 ScheduleRegistry 声明 toggleable 的任务会读写）',
                'after'   => 'current_run_id',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('schedule_lock');

        if ($table->hasColumn('enabled')) {
            $table->removeColumn('enabled')->update();
        }
    }
}
