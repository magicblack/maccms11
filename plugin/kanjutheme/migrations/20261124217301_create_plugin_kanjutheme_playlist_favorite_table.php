<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 用户收藏他人公开片单（片单广场 / 详情「收藏片单」）。
 */
final class CreatePluginKanjuthemePlaylistFavoriteTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_playlist_favorite', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：用户收藏的片单',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '主键'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '用户 user.id'])
            ->addColumn('playlist_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '片单 plugin_kanjutheme_playlist.id'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '收藏时间'])
            ->addIndex(['user_id', 'playlist_id'], ['unique' => true, 'name' => 'uk_user_playlist'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->addIndex(['playlist_id'], ['name' => 'idx_playlist'])
            ->create();
    }
}
