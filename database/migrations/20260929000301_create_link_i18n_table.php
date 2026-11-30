<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「内容多语言」计划任务包 19J-1（ §4.1.1）：新增 `link_i18n`，照抄六个既有 `*_i18n` 表
 * （`vod_i18n`/`art_i18n`/`manga_i18n`/`actor_i18n`/`role_i18n`/
 * `topic_i18n`/`website_i18n`/`live_i18n`）同构的表形状——复合主键
 * `[link_id, lang]`、InnoDB、`utf8mb4_0900_ai_ci`，读写全部走既有共用仓储
 * `app\common\service\content\ContentI18nRepository`，不新开专用类。
 *
 * `link` 只有一个可译字段 `name`（v10 视角对应 `mac_content_lang_fields
 * ('link') = ['link_name']`），与 `live_i18n` 同属"薄字段集合表"。
 *
 * `link_i18n.name` 列宽 60，与主表 `link.name`（见
 * `database/migrations/20260910000007_create_actor_topic_website_live_tables.php`
 * 第 307 行 `limit => 60`）保持一致，同 `website_i18n.name` 用
 * `$maxLengthOverrides` 覆盖 `ContentI18nRepository` 默认 255 的做法一致，
 * 不假设可译字段列宽一定是 255。
 *
 * 不加外键（同仓库既有 `*_i18n` 表风格，级联删除在 `LinkService` 应用层做，
 * 同 `LiveService::delete()` 既定模式）；复合主键本身已支持按 `link_id`
 * 前缀查询，不需要额外索引（同 `website_i18n`/`live_i18n` 既定做法）。
 * Phinx `change()` 能自动生成对称的逆向操作，up/down 天然幂等。
 */
final class CreateLinkI18nTable extends Migrator
{
    public function change(): void
    {
        $this->table('link_i18n', [
            'id'      => false, 'primary_key' => ['link_id', 'lang'],
            'engine'  => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci',
            'comment' => '友情链接译文',
        ])
            ->addColumn('link_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '友情链接 ID -> link.id'])
            ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'comment' => '语言代码 zh-Hans/zh-Hant/en/ja/ko/de/es/fr/pt'])
            ->addColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '该语言下的链接名称'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '译文状态 0=机翻未校对 1=人工已校对'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'default' => 'manual', 'comment' => '译文来源 manual=人工 mt=机器翻译'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '译文更新时间'])
            ->create();
    }
}
