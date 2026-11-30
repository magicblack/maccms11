<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 会员 AI 文生图：任务本体在 `ai_task`（`task_kind = member_image`），
 * 本表只记归属与扣费流水——`task_id` 即 `ai_task.id`，`user_id` 用于「只能看自己的」与「每会员进行中任务数」，
 * `ledger_id` 是 `ai_member_quota_ledger.id`（额度关闭时为 0），出图失败按它退还。
 *
 * 不加外键（与全仓库既有风格一致）。up/down 都先查表在不在，重复执行不出错。
 */
final class CreateAiMemberImageTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('ai_member_image')) {
            return;
        }
        $this->table('ai_member_image', ['id' => false, 'primary_key' => 'task_id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '会员 AI 文生图任务归属'])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => 'ai_task.id'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID'])
            ->addColumn('ledger_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'ai_member_quota_ledger.id，额度关闭时 0'])
            ->addColumn('thread_id', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '所属 AI 对话（可选）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addIndex(['user_id', 'task_id'], ['name' => 'idx_user_task'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('ai_member_image')) {
            $this->table('ai_member_image')->drop()->save();
        }
    }
}
