<?php

declare(strict_types=1);

use think\migration\Migrator;

/** kanjutheme：片单条目。无物理 FK；级联在 Service 事务内完成。 */
final class CreatePluginKanjuthemePlaylistItemTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_playlist_item', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：片单条目',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '主键'])
            ->addColumn('playlist_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '片单 id（逻辑外键）'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '影片 vod.id'])
            ->addColumn('sort', 'integer', ['signed' => true, 'null' => false, 'default' => 0, 'comment' => '越小越前'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '加入时间'])
            ->addIndex(['playlist_id', 'vod_id'], ['unique' => true, 'name' => 'uk_playlist_vod'])
            ->addIndex(['playlist_id'], ['name' => 'idx_playlist'])
            ->create();
    }
}
