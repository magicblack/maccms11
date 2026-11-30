<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 给 vod/art/manga 三张内容主表补 `seo_title`/`seo_des` 两列（阶段 16
 * 「AI 与数据分析」计划任务包 16D）：`ai_suggestion.type` 里的
 * `seo_title`/`seo_description` 两种建议采纳后需要写回内容表，但
 * vod/art/manga 建表时（`20260910000004/5/6_create_*_tables.php`，
 * "由 schema 快照生成……以后调整结构请新增 migration"）没有预留这两列
 * ——**实测核对**（`20260910000003_create_taxonomy_tables.php`/
 * `20260910000007_create_actor_topic_website_live_tables.php`）：
 * 全站已有 `seo_title`/`seo_key`/`seo_des` 三列的只有 `type`/`type_i18n`
 * 与 `topic`/`topic_i18n` 两组表，`actor`/`website`/`live`（及其
 * `_i18n`）一列都没有——早先文档误写成"`type`/`actor`/`topic`/
 * `website`/`live` 五张表已有"，已订正。本迁移把 `type`/`topic` 的
 * `seo_title`/`seo_des` 两列（不含 `seo_key`，见下）同一形状补齐到
 * 内容三表，字段语义与既有列完全一致（纯文本，站长/AI 建议可写，不含
 * 渲染逻辑）。
 *
 * **为何不带 `seo_key`**：`app\common\enum\AiSuggestionType` 只定义了
 * `SeoTitle`/`SeoDescription` 两种建议类型，没有关键词（keyword）类型
 * ——AI 生成"关键词列表"与生成"标题/描述"是不同性质的任务（前者是
 * 结构化的词表，不是一段可以直接套 `original_value`/`suggested_value`
 * 单一文本字段比较口径的自然语言文本），本包未设计这类建议，因此
 * 没有需要写回的目标字段，`seo_key` 不在本次补列范围内。
 *
 * **有意不做**：`app\common\service\seo\SeoMetaService` 详情页渲染
 * （`loadDetailValues()`）目前只读 `name`/`type_name`/`year` 三个占位符，
 * 不读本迁移新增的两列——把它们接进详情页 `<title>`/`<meta
 * name="description">` 渲染属于前台/模板消费方的改动，不在本任务包
 * 范围内（本包只交付后端 + 契约，不碰 `theme/`）。这与既有的
 * `type.seo_title` 未被 `SeoMetaService` 读取是同一类"字段已建、消费方
 * 尚未接入"的状态，见 `docs/contracts/ai.md`/16C 交接记录——两处都是
 * 已知的、留给后续任务包评估的空缺，不是本迁移遗漏。
 *
 * `up()`/`down()` 均先 `hasColumn()` 判断，允许重复执行（migrate:run ->
 * rollback -> run 三连幂等）。不加索引（纯展示/建议目标字段，不参与
 * 查询筛选）。
 */
final class AddSeoFieldsToContentTables extends Migrator
{
    private const TABLES = ['vod', 'art', 'manga'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            $table = $this->table($tableName);

            if (!$table->hasColumn('seo_title')) {
                $table->addColumn('seo_title', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'after' => 'blurb', 'comment' => 'SEO 标题（16D AI 建议采纳目标字段，同 type/topic 两表既有同名列语义）']);
            }

            if (!$table->hasColumn('seo_des')) {
                $table->addColumn('seo_des', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'after' => 'seo_title', 'comment' => 'SEO 描述（16D AI 建议采纳目标字段，同 type/topic 两表既有同名列语义）']);
            }

            $table->update();
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            $table = $this->table($tableName);

            if ($table->hasColumn('seo_des')) {
                $table->removeColumn('seo_des');
            }

            if ($table->hasColumn('seo_title')) {
                $table->removeColumn('seo_title');
            }

            $table->update();
        }
    }
}
