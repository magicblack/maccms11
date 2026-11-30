<?php

declare(strict_types=1);

use app\common\service\schedule\BuiltinContentCheckTask;
use think\migration\Migrator;

/**
 * ：内置停用的资源检测定时任务（照 v10 `Timming.php::ensureBuiltinTasks()`，定义见 {@see BuiltinContentCheckTask}）。
 *
 * 已有任何 `action_type=content_check` 或同名任务时不插入（站长自建的、v10 迁入的都不动），重复执行不新增；
 * down 只删仍是播种原样的那一行，站长启用或改过的保留。
 */
final class SeedBuiltinContentCheckTask extends Migrator
{
    public function up(): void
    {
        $exists = $this->fetchRow(
            "SELECT `id` FROM `custom_schedule_task` WHERE `action_type` = 'content_check' OR `name` = '" . BuiltinContentCheckTask::NAME . "' LIMIT 1",
        );
        if ($exists !== false) {
            return;
        }
        $this->table('custom_schedule_task')->insert(BuiltinContentCheckTask::row(date('Y-m-d H:i:s')))->saveData();
    }

    public function down(): void
    {
        $row = $this->fetchRow("SELECT * FROM `custom_schedule_task` WHERE `name` = '" . BuiltinContentCheckTask::NAME . "'");
        if ($row === false || !BuiltinContentCheckTask::isPristine($row)) {
            return;
        }
        $this->execute('DELETE FROM `custom_schedule_task` WHERE `id` = ' . (int) $row['id']);
    }
}
