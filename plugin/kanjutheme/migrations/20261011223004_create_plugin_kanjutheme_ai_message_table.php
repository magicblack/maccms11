<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use think\migration\Migrator;

/** kanjutheme：AI 会话消息。索引 (session_id, id)；content MEDIUMTEXT。 */
final class CreatePluginKanjuthemeAiMessageTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_ai_message', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：AI 会话消息',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '主键'])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '会话 id（逻辑外键）'])
            ->addColumn('role', 'string', ['limit' => 16, 'null' => false, 'comment' => 'user|assistant|system'])
            ->addColumn('content', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => false, 'comment' => '消息正文（纯文本）'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '创建时间'])
            ->addIndex(['session_id', 'id'], ['name' => 'idx_session_id'])
            ->create();
    }
}
