<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 六张内容译文表补 v10 可译字段。
 *
 * 全部 `varchar(255) NOT NULL DEFAULT ''`：v10 译文存在 `mac_content_lang.data` JSON 里，没有逐字段长度限制，译文常比原文长
 * （「美国」→「United States of America」），照主表列宽（area 20、starsign 10……）会在迁移时截断。空串 = 没有译文，前台回落原文。
 * 影片/网址的「语言」字段列名是 `language`：译文表已有 `lang` 列（语言代码，主键的一部分），不能同名。
 * 文章 `title`/`note`（按页）与专题 `type` 不在本迁移，见 「范围」。
 *
 * 可逆、幂等：up/down 逐列先判是否存在。
 */
final class AddV10FieldsToContentI18n extends Migrator
{
    /** @var array<string, array<int, string>> */
    private const COLUMNS = [
        'vod_i18n'     => ['tag', 'class', 'area', 'language', 'version', 'state'],
        'art_i18n'     => ['tag', 'class'],
        'manga_i18n'   => ['tag', 'class'],
        'actor_i18n'   => ['area', 'birth_area', 'starsign', 'school', 'remarks', 'works', 'tag', 'class'],
        'website_i18n' => ['area', 'language', 'tag', 'class', 'remarks'],
        'topic_i18n'   => ['remarks', 'tag'],
    ];

    private const COMMENTS = [
        'tag'        => '标签译文（逗号分隔，v10 *_tag）',
        'class'      => '扩展分类译文（逗号分隔，v10 *_class）',
        'area'       => '地区译文',
        'language'   => '语言译文（v10 *_lang；不叫 lang——译文表的 lang 是语言代码主键列）',
        'version'    => '版本译文',
        'state'      => '资源状态译文',
        'birth_area' => '出生地译文（v10 actor_birtharea）',
        'starsign'   => '星座译文',
        'school'     => '毕业院校译文',
        'remarks'    => '备注译文',
        'works'      => '代表作译文',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            if (!$this->hasTable($name)) {
                continue;
            }
            $table   = $this->table($name);
            $changed = false;
            foreach ($columns as $column) {
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => self::COMMENTS[$column]]);
                    $changed = true;
                }
            }
            if ($changed) {
                $table->update();
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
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
