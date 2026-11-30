<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 4B「专题与网址导航后台」计划任务 4B-1/4B-2 要求 `topic`/`website`
 * 提供与 `art`/`vod`/`manga`/`actor`/`role` 一致的回收站三段式端点
 * （`recycle`/`restore`/物理 `delete`），但
 * `20260910000007_create_actor_topic_website_live_tables.php` 生成这两张
 * 主表时没有带上 `recycled_at` 列（该文件由 schema 快照生成，注释明确写着
 * 「以后调整结构请新增 migration，不要改本文件」）。
 *
 * 补齐两张表各自的 `recycled_at`（NULL=正常，非 NULL=已进回收站）+
 * `idx_recycle` 索引，字段定义、索引命名与
 * `20260912000001_add_recycled_at_to_actor_role.php`（以及 `art`/`vod`/
 * `manga`）逐字一致，保持回收站列的口径全站统一。
 */
final class AddRecycledAtToTopicWebsite extends Migrator
{
    public function change(): void
    {
        $this->table('topic')
            ->addColumn('recycled_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '进回收站时间，NULL=正常'])
            ->addIndex(['recycled_at'], ['name' => 'idx_recycle'])
            ->update();

        $this->table('website')
            ->addColumn('recycled_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '进回收站时间，NULL=正常'])
            ->addIndex(['recycled_at'], ['name' => 'idx_recycle'])
            ->update();
    }
}
