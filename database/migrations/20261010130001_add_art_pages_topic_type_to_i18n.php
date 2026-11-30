<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 文章译文补按页的 title/note、专题译文补 type。
 *
 * - v10 `admin/controller/Art.php:294-298`：文章译文的 `art_title`/`art_note`/`art_content` 都按页、以 `$$$` 拼接存储，
 *   `art_i18n` 原来只有 `content` 一列。新列与主表 `art.title`/`art.note` 同型（mediumtext NULL）。
 * - v10 `common.php:3782` `topic_type` 可译；`topic_i18n.type` 照 #742 补充字段口径 `varchar(255) NOT NULL DEFAULT ''`，空串 = 无译文。
 *
 * 可逆、幂等：up/down 逐列先判是否存在。
 */
final class AddArtPagesTopicTypeToI18n extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('art_i18n')) {
            $table   = $this->table('art_i18n');
            $changed = false;
            if (!$table->hasColumn('title')) {
                $table->addColumn('title', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '分页小节标题译文（$$$ 分隔，同 art.title）']);
                $changed = true;
            }
            if (!$table->hasColumn('note')) {
                $table->addColumn('note', 'text', ['limit' => 16777215, 'null' => true, 'default' => null, 'comment' => '分页备注译文（$$$ 分隔，同 art.note）']);
                $changed = true;
            }
            if ($changed) {
                $table->update();
            }
        }

        if ($this->hasTable('topic_i18n')) {
            $table = $this->table('topic_i18n');
            if (!$table->hasColumn('type')) {
                $table->addColumn('type', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '专题类型译文（v10 topic_type，原文在 topic.mid_scope）'])->update();
            }
        }
    }

    public function down(): void
    {
        foreach (['art_i18n' => ['title', 'note'], 'topic_i18n' => ['type']] as $name => $columns) {
            if (!$this->hasTable($name)) {
                continue;
            }
            $table   = $this->table($name);
            $changed = false;
            foreach ($columns as $column) {
                if ($table->hasColumn($column)) {
                    $table->removeColumn($column);
                    $changed = true;
                }
            }
            if ($changed) {
                $table->update();
            }
        }
    }
}
