<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 会员 AI 用量：
 *
 * - `ai_member_quota_usage`：每位会员每个自然日（站点时区，`day` = `Ymd`）一行，`used` 是当日已用量。扣减是单条条件更新
 *   `UPDATE ... SET used = used + n WHERE user_id=? AND day=? AND used + n <= 额度`，并发下由 InnoDB 行锁串行化，不会超扣；
 *   跨日自然换到新的一行，不需要定时重置任务。
 * - `ai_member_quota_ledger`：每次扣减一条流水（用途、数量、关联对象），`status` 1=已扣 2=已退。退还是条件更新
 *   `WHERE id=? AND status=1`，重复退还不再加回。
 *
 * 不加外键（与全仓库既有风格一致）。up/down 都先查表在不在，重复执行不出错（迁移幂等，）。
 */
final class CreateAiMemberQuotaTables extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('ai_member_quota_usage')) {
            $this->table('ai_member_quota_usage', ['id' => false, 'primary_key' => ['user_id', 'day'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '会员 AI 每日用量'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID'])
                ->addColumn('day', 'integer', ['signed' => false, 'null' => false, 'comment' => '站点时区自然日 Ymd'])
                ->addColumn('used', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日已用量'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后一次扣减/退还时间'])
                ->create();
        }

        if (!$this->hasTable('ai_member_quota_ledger')) {
            $this->table('ai_member_quota_ledger', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '会员 AI 用量扣减流水'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '流水 ID'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID'])
                ->addColumn('day', 'integer', ['signed' => false, 'null' => false, 'comment' => '扣减所属自然日 Ymd（退还时加回这一天）'])
                ->addColumn('purpose', 'string', ['limit' => 32, 'null' => false, 'comment' => '用途：ai_search_smart / ai_image / ai_playlist …'])
                ->addColumn('amount', 'integer', ['signed' => false, 'null' => false, 'comment' => '扣减数量'])
                ->addColumn('ref_type', 'string', ['limit' => 32, 'null' => true, 'default' => null, 'comment' => '关联对象类型（调用方自定）'])
                ->addColumn('ref_id', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '关联对象 ID（调用方自定）'])
                ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1=已扣 2=已退'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '扣减时间'])
                ->addColumn('refunded_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '退还时间'])
                ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_created'])
                ->addIndex(['ref_type', 'ref_id'], ['name' => 'idx_ref'])
                ->create();
        }
    }

    public function down(): void
    {
        foreach (['ai_member_quota_ledger', 'ai_member_quota_usage'] as $name) {
            if ($this->hasTable($name)) {
                $this->table($name)->drop()->save();
            }
        }
    }
}
