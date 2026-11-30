<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 午夜剧场插件自带的「AI 片单生成」整套撤除（前台早已改走核心 `POST /api/ai/playlists`）：
 * - `plugin_kanjutheme_midnight_image`：图片模式临时上传落在节点本地 `runtime/`（违反无状态铁律），且生成时从未读取；
 * - `plugin_kanjutheme_midnight_playlist(_item)`：插件生成任务表，队列 `kanju.midnight` 从未登记，前台也不再调用。
 * down() 按原结构重建（空表）。
 */
final class DropKanjuthemeMidnightGenerationTables extends Migrator
{
    private const TABLES = ['plugin_kanjutheme_midnight_image', 'plugin_kanjutheme_midnight_playlist_item', 'plugin_kanjutheme_midnight_playlist'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('plugin_kanjutheme_midnight_playlist')) {
            $this->table('plugin_kanjutheme_midnight_playlist', [
                'id'          => false,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => 'kanjutheme：午夜 AI 片单生成任务（已废弃）',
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
        }
        if (!$this->hasTable('plugin_kanjutheme_midnight_playlist_item')) {
            $this->table('plugin_kanjutheme_midnight_playlist_item', [
                'id'          => false,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => 'kanjutheme：午夜片单条目（已废弃）',
            ])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true])
                ->addColumn('playlist_id', 'biginteger', ['signed' => false, 'null' => false])
                ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('sort_order', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('title', 'string', ['limit' => 120, 'null' => false, 'default' => ''])
                ->addColumn('poster_url', 'string', ['limit' => 500, 'null' => false, 'default' => ''])
                ->addIndex(['playlist_id', 'sort_order'], ['name' => 'idx_playlist_sort'])
                ->create();
        }
        if (!$this->hasTable('plugin_kanjutheme_midnight_image')) {
            $this->table('plugin_kanjutheme_midnight_image', [
                'id'          => false,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => 'kanjutheme：午夜图片模式临时上传（已废弃）',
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
}
