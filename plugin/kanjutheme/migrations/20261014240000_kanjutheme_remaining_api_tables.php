<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：反馈、跳过、偏好标签、文生图任务。 */
final class KanjuthemeRemainingApiTables extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_report_event', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：用户反馈事件',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('client_id', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
            ->addColumn('event_type', 'string', ['limit' => 32, 'null' => false, 'default' => 'user_feedback'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('message', 'text', ['null' => false])
            ->addColumn('client_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_created'])
            ->addIndex(['event_type'], ['name' => 'idx_type'])
            ->create();

        $this->table('plugin_kanjutheme_skip_setting', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：跳过片头片尾',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('intro_end_sec', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('outro_start_sec', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['user_id', 'vod_id'], ['unique' => true, 'name' => 'uk_user_vod'])
            ->create();

        $this->table('plugin_kanjutheme_preference_label', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：内容偏好标签',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('label', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();

        $this->table('plugin_kanjutheme_ai_image_job', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：文生图任务',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('prompt', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'pending'])
            ->addColumn('image_url', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
            ->addColumn('error_message', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('quota_charged', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('completed_at', 'datetime', ['null' => true])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_created'])
            ->create();
    }
}
