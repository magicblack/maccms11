<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * AI 片单生成：任务本体在 `ai_task`（`task_kind = member_playlist`），
 * 本表记归属、扣费流水、入参、阶段与取消——`task_id` 即 `ai_task.id`，`ledger_id` 是 `ai_member_quota_ledger.id`（额度关闭时为 0），
 * `annex_id` 是图片模式上传图在 `annex` 的行（对象存储）。
 *
 * 不加外键（与全仓库既有风格一致）。up/down 都先查表在不在，重复执行不出错。
 */
final class CreateAiPlaylistTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('ai_playlist')) {
            return;
        }
        $this->table('ai_playlist', ['id' => false, 'primary_key' => 'task_id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 片单生成任务'])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => 'ai_task.id'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '会员 ID'])
            ->addColumn('ledger_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'ai_member_quota_ledger.id，额度关闭时 0'])
            ->addColumn('mode', 'string', ['limit' => 10, 'null' => false, 'default' => 'text', 'comment' => 'text / image'])
            ->addColumn('theme', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '主题'])
            ->addColumn('annex_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '图片模式的上传图 annex.id'])
            ->addColumn('type_ids', 'string', ['limit' => 255, 'null' => false, 'default' => '[]', 'comment' => '分类范围（JSON 数组）'])
            ->addColumn('item_count', 'integer', ['signed' => false, 'null' => false, 'default' => 12, 'comment' => '片单条数'])
            ->addColumn('stage', 'string', ['limit' => 20, 'null' => true, 'default' => null, 'comment' => 'understand / recall / rank / write'])
            ->addColumn('canceled_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '取消时间'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addIndex(['user_id', 'task_id'], ['name' => 'idx_user_task'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('ai_playlist')) {
            $this->table('ai_playlist')->drop()->save();
        }
    }
}
