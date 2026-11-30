<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * kanjutheme：AI 会话支持游客 client_id；消息 payload_json 存工具卡。
 *
 * 用 up()/down() 而非 change()：`changeColumn()` 不能被 phinx 自动反向（插件卸载走 migrateDown 会抛
 * IrreversibleMigrationException）。down() 先删掉游客会话（user_id 为 NULL 的行）再把列改回 NOT NULL。
 */
final class KanjuthemeAiSessionGuest extends Migrator
{
    public function up(): void
    {
        $session = $this->table('plugin_kanjutheme_ai_session');
        if (!$session->hasColumn('client_id')) {
            $session
                ->addColumn('client_id', 'string', [
                    'limit'   => 36,
                    'null'    => true,
                    'default' => null,
                    'comment' => '游客标识（X-Client-Id）',
                ])
                ->addIndex(['client_id', 'updated_at'], ['name' => 'idx_client_updated'])
                ->update();
        }
        $session
            ->changeColumn('user_id', 'integer', [
                'signed'  => false,
                'null'    => true,
                'default' => null,
                'comment' => '所属 user.id；游客为 NULL',
            ])
            ->update();

        $message = $this->table('plugin_kanjutheme_ai_message');
        if (!$message->hasColumn('payload_json')) {
            $message
                ->addColumn('payload_json', 'json', [
                    'null'    => true,
                    'comment' => '工具卡等结构化 JSON',
                ])
                ->update();
        }
    }

    public function down(): void
    {
        $message = $this->table('plugin_kanjutheme_ai_message');
        if ($message->hasColumn('payload_json')) {
            $message->removeColumn('payload_json')->update();
        }

        $session = $this->table('plugin_kanjutheme_ai_session');
        $this->execute('DELETE FROM plugin_kanjutheme_ai_message WHERE session_id IN (SELECT id FROM plugin_kanjutheme_ai_session WHERE user_id IS NULL)');
        $this->execute('DELETE FROM plugin_kanjutheme_ai_session WHERE user_id IS NULL');
        $session
            ->changeColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '所属 user.id'])
            ->update();
        if ($session->hasIndexByName('idx_client_updated')) {
            $session->removeIndexByName('idx_client_updated')->update();
        }
        if ($session->hasColumn('client_id')) {
            $session->removeColumn('client_id')->update();
        }
    }
}
