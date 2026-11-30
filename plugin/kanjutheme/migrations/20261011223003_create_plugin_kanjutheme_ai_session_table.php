<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：AI 搜会话。索引 (user_id, updated_at) 供侧栏最近会话。 */
final class CreatePluginKanjuthemeAiSessionTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_ai_session', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：AI 搜会话',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '主键（亦作 /ai-chat/:id）'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '所属 user.id'])
            ->addColumn('title', 'string', ['limit' => 80, 'null' => false, 'comment' => '标题（默认首条用户问句截断）'])
            ->addColumn('preview', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '侧栏摘要'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => false, 'comment' => '更新时间（侧栏排序）'])
            ->addIndex(['user_id', 'updated_at'], ['name' => 'idx_user_updated'])
            ->create();
    }
}
