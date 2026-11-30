<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * kanjutheme：用户片单。
 *
 * 表审硬要求：
 * - share_code：NULL=未生成 + UNIQUE（禁止 DEFAULT '' + unique）
 * - system_key：系统单='fav'，自建=NULL；UNIQUE(user_id, system_key)
 * - 禁止 UNIQUE(user_id, is_system)（会把自建片单也锁成每用户最多 1 条）
 * - 探索索引：(visibility, fav_count) / (visibility, created_at)
 */
final class CreatePluginKanjuthemePlaylistTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_kanjutheme_playlist', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'kanjutheme：用户片单',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '主键'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '创建者 user.id'])
            ->addColumn('title', 'string', ['limit' => 80, 'null' => false, 'comment' => '标题'])
            ->addColumn('summary', 'string', ['limit' => 200, 'null' => false, 'default' => '', 'comment' => '简介'])
            ->addColumn('cover', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '封面 URL'])
            ->addColumn('is_system', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '1=系统收藏单'])
            ->addColumn('system_key', 'string', ['limit' => 16, 'null' => true, 'comment' => "系统单=fav；自建=NULL"])
            ->addColumn('visibility', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0私有 1公开'])
            ->addColumn('share_code', 'string', ['limit' => 16, 'null' => true, 'comment' => '分享码；未生成必须 NULL'])
            ->addColumn('fav_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被收藏次数'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => false, 'comment' => '更新时间'])
            ->addIndex(['share_code'], ['unique' => true, 'name' => 'uk_share_code'])
            ->addIndex(['user_id', 'system_key'], ['unique' => true, 'name' => 'uk_user_system_key'])
            ->addIndex(['user_id'], ['name' => 'idx_user'])
            ->addIndex(['user_id', 'is_system'], ['name' => 'idx_user_is_system'])
            ->addIndex(['visibility', 'fav_count'], ['name' => 'idx_vis_fav'])
            ->addIndex(['visibility', 'created_at'], ['name' => 'idx_vis_created'])
            ->create();
    }
}
