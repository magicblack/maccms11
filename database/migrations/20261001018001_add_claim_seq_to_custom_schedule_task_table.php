<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `custom_schedule_task` 新增 `claim_seq`。
 *
 * `runNow()` 用条件 UPDATE 认领任务（`WHERE next_run_at = 读到的原值`）。MySQL 对「新值与旧值逐字节相同」的
 * UPDATE 返回 0 行受影响，同一秒内顺序点击两次时第二次三列（`next_run_at`/`last_run_at`/`updated_at`）都没变，
 * 被误判成认领竞争失败。`claim_seq` 是每次认领 +1 的版本号：条件命中时至少有一列变化，`affected` 恒为 1；
 * 并发时多个请求读到同一 `(next_run_at, claim_seq)`，只有一个能命中。
 *
 * **幂等**：`up()` 用 `hasColumn()` 判断，已存在不再添加；`down()` 同样判断后再删，重复执行不报错。
 */
final class AddClaimSeqToCustomScheduleTaskTable extends Migrator
{
    public function up(): void
    {
        $table = $this->table('custom_schedule_task');

        if (!$table->hasColumn('claim_seq')) {
            $table->addColumn('claim_seq', 'biginteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '认领版本号，每次认领 +1，用来区分同一秒内的多次认领',
                'after'   => 'next_run_at',
            ])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('custom_schedule_task');

        if ($table->hasColumn('claim_seq')) {
            $table->removeColumn('claim_seq')->update();
        }
    }
}
