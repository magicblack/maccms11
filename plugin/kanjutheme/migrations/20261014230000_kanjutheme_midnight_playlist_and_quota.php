<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：午夜 AI 片单 + 用户词元余额 + 临时上传图。 */
final class KanjuthemeMidnightPlaylistAndQuota extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_user_quota', [
            'id'          => false,
            'primary_key' => 'user_id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：登录用户词元余额',
        ])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => 'user.id'])
            ->addColumn('balance', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '剩余词元'])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->create();

        $this->table('plugin_kanjutheme_midnight_playlist', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：午夜 AI 片单生成任务',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('theme', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
            ->addColumn('mode', 'string', ['limit' => 32, 'null' => false, 'default' => 'composite'])
            ->addColumn('image_id', 'biginteger', ['signed' => false, 'null' => true, 'comment' => '图片模式临时图'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'queued', 'comment' => 'queued|generating|completed|failed'])
            ->addColumn('error_message', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('quota_charged', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addColumn('completed_at', 'datetime', ['null' => true])
            ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_created'])
            ->create();

        $this->table('plugin_kanjutheme_midnight_playlist_item', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：午夜片单条目',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('playlist_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('sort_order', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('title', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
            ->addColumn('poster_url', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
            ->addIndex(['playlist_id', 'sort_order'], ['name' => 'idx_playlist_sort'])
            ->create();

        $this->table('plugin_kanjutheme_midnight_image', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：午夜图片模式临时上传',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('storage_path', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
            ->addColumn('expires_at', 'datetime', ['null' => false])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->create();
    }
}
