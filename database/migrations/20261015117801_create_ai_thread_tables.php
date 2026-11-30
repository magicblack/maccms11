<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * AI 找片会话：
 *
 * - `ai_thread`：一个会话一行。对外 id 是 `uid`（`thr_` + 24 位十六进制），不暴露自增 id。归属：登录会员按 `user_id`，
 *   游客按 `client_id`（请求头 `X-Client-Id`），二者只有一个非空。`status` 1=正常 2=归档。
 * - `ai_thread_message`：会话消息。`response_id` 是产生这条消息的那次 `/api/ai/responses` 的 id（`resp_` + 24 位十六进制），
 *   用于 `previous_response_id` 续聊；`payload` 存助手消息的卡片、诊断与追问；`context` 存续聊时交给模型的那一层消息。
 *
 * 不加外键（与全仓库既有风格一致）。up/down 都先查表在不在，重复执行不出错（迁移幂等；Migration 用例会删掉最新迁移的版本行重跑，
 * 见 ）。
 */
final class CreateAiThreadTables extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('ai_thread')) {
            $this->table('ai_thread', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 找片会话'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '会话 ID（内部）'])
                ->addColumn('uid', 'string', ['limit' => 32, 'null' => false, 'comment' => '对外会话 ID thr_xxx'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，游客为 0'])
                ->addColumn('client_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '游客客户端 ID（X-Client-Id），会员为空串'])
                ->addColumn('title', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => '标题（首个问题截断）'])
                ->addColumn('search_mode', 'string', ['limit' => 16, 'null' => false, 'default' => 'fast', 'comment' => '最近一次的检索档位 fast/thinking'])
                ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1=正常 2=归档'])
                ->addColumn('message_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '消息条数'])
                ->addColumn('last_response_id', 'string', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '最近一次响应 ID'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次对话时间'])
                ->addIndex(['uid'], ['unique' => true, 'name' => 'uk_uid'])
                ->addIndex(['user_id', 'status', 'updated_at'], ['name' => 'idx_user'])
                ->addIndex(['client_id', 'status', 'updated_at'], ['name' => 'idx_client'])
                ->create();
        }

        if (!$this->hasTable('ai_thread_message')) {
            $this->table('ai_thread_message', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'AI 找片会话消息'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '消息 ID'])
                ->addColumn('thread_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '-> ai_thread.id'])
                ->addColumn('response_id', 'string', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '产生本条消息的响应 ID'])
                ->addColumn('role', 'string', ['limit' => 16, 'null' => false, 'comment' => 'user / assistant'])
                ->addColumn('content', 'text', ['limit' => 16777215, 'null' => false, 'comment' => '消息正文'])
                ->addColumn('payload', 'json', ['null' => true, 'default' => null, 'comment' => '助手消息的卡片、诊断、追问'])
                ->addColumn('context', 'json', ['null' => true, 'default' => null, 'comment' => '续聊时交给模型的消息'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
                ->addIndex(['thread_id', 'id'], ['name' => 'idx_thread'])
                ->addIndex(['response_id'], ['name' => 'idx_response'])
                ->create();
        }
    }

    public function down(): void
    {
        foreach (['ai_thread_message', 'ai_thread'] as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }
}
