<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * AI 找片客户端工具与反馈：
 *
 * - `ai_client_action`：模型调用客户端工具（播放器动作）后待前端回传的动作，一个动作一行。对外 id 是 `action_id`
 *   （`act_` + 24 位十六进制）。`status` 1=待回传 2=已消费；回传时 `UPDATE ... WHERE status=1` 抢占，保证同一动作只推进一次。
 *   `state` 存续接时交给模型的消息快照、请求与本轮工具循环状态（`app\common\service\aichat\AiClientActionService`）。
 * - `ai_response_feedback`：对某次响应的评价 / 报错（`POST /api/ai/responses/{response_id}/feedback`）。归属同会话：
 *   会员按 `user_id`，游客按 `client_id`。
 *
 * 不加外键（与全仓库既有风格一致）。up/down 都先查表在不在，重复执行不出错（迁移幂等，见 ）。
 */
final class CreateAiClientActionTables extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('ai_client_action')) {
            $this->table('ai_client_action', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 找片待回传的客户端动作'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '动作 ID（内部）'])
                ->addColumn('action_id', 'string', ['limit' => 32, 'null' => false, 'comment' => '对外动作 ID act_xxx'])
                ->addColumn('thread_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '-> ai_thread.id'])
                ->addColumn('response_id', 'string', ['limit' => 40, 'null' => false, 'comment' => '下发本动作的响应 ID'])
                ->addColumn('name', 'string', ['limit' => 40, 'null' => false, 'comment' => '客户端工具名'])
                ->addColumn('arguments', 'json', ['null' => true, 'default' => null, 'comment' => '下发给前端的参数'])
                ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1=待回传 2=已消费'])
                ->addColumn('state', 'json', ['null' => true, 'default' => null, 'comment' => '续接用的消息快照、请求与循环状态'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
                ->addColumn('consumed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '回传时间'])
                ->addIndex(['action_id'], ['unique' => true, 'name' => 'uk_action'])
                ->addIndex(['response_id'], ['name' => 'idx_response'])
                ->addIndex(['thread_id'], ['name' => 'idx_thread'])
                ->create();
        }

        if (!$this->hasTable('ai_response_feedback')) {
            $this->table('ai_response_feedback', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 找片响应反馈'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '反馈 ID'])
                ->addColumn('response_id', 'string', ['limit' => 40, 'null' => false, 'comment' => '被反馈的响应 ID'])
                ->addColumn('thread_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '-> ai_thread.id'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，游客为 0'])
                ->addColumn('client_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '游客客户端 ID，会员为空串'])
                ->addColumn('kind', 'string', ['limit' => 16, 'null' => false, 'comment' => 'feedback / bug_report'])
                ->addColumn('rating', 'string', ['limit' => 8, 'null' => false, 'default' => '', 'comment' => 'up / down，可空'])
                ->addColumn('reason', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '原因'])
                ->addColumn('detail', 'json', ['null' => true, 'default' => null, 'comment' => '附加信息（标量键值）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近修改时间'])
                ->addIndex(['response_id', 'kind'], ['name' => 'idx_response'])
                ->addIndex(['kind', 'rating', 'id'], ['name' => 'idx_kind'])
                ->create();
        }
    }

    public function down(): void
    {
        foreach (['ai_response_feedback', 'ai_client_action'] as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }
}
