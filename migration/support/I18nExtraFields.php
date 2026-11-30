<?php

declare(strict_types=1);

namespace migration\support;

/**
 * 内容译文的 v10 补充字段：`mac_content_lang.data` 键 → 各 `*_i18n` 新列，及 v10 写入时过 `mac_filter_xss()` 的子集。
 *
 * - 字段表照 v10 `application/common.php:3772-3786` `mac_content_lang_fields()`，只列本 issue 新补的列，另含 #792 的专题 `type`（迁移 `20261010130001`）；文章按页的 title/note 由 `ArtI18nStep` 自己处理；
 * - 过滤子集照 v10 `common.php:3788-3802` `mac_content_lang_xss_fields()`（影片不过滤）。v10 `mac_filter_xss()` 是「去标签 + 实体转义」，
 *   这里只做去标签：v11 输出时转义，存入实体会被二次转义（同既有迁移步骤的口径，例如 `UserPmStep` 解转义）；
 * - `*_lang`（内容语言）落 `language` 列：译文表的 `lang` 是语言代码主键列；
 * - 新列都是 `varchar(255)`（迁移 `20261010110001_add_v10_fields_to_content_i18n`），超长截断，同既有字段做法。
 */
final class I18nExtraFields
{
    public const MAX_LENGTH = 255;

    /** @var array<string, array<string, string>> 内容类型 => [data 键 => 列] */
    private const MAP = [
        'vod'     => ['vod_tag' => 'tag', 'vod_class' => 'class', 'vod_area' => 'area', 'vod_lang' => 'language', 'vod_version' => 'version', 'vod_state' => 'state'],
        'art'     => ['art_tag' => 'tag', 'art_class' => 'class'],
        'manga'   => ['manga_tag' => 'tag', 'manga_class' => 'class'],
        'actor'   => ['actor_area' => 'area', 'actor_birtharea' => 'birth_area', 'actor_starsign' => 'starsign', 'actor_school' => 'school', 'actor_remarks' => 'remarks', 'actor_works' => 'works', 'actor_tag' => 'tag', 'actor_class' => 'class'],
        'website' => ['website_area' => 'area', 'website_lang' => 'language', 'website_tag' => 'tag', 'website_class' => 'class', 'website_remarks' => 'remarks'],
        'topic'   => ['topic_remarks' => 'remarks', 'topic_tag' => 'tag', 'topic_type' => 'type'],
    ];

    /** @var array<string, array<int, string>> 内容类型 => 需要去标签的列（v10 过滤子集里属于本 issue 新列的部分） */
    private const STRIP = [
        'vod'     => [],
        'art'     => ['tag', 'class'],
        'manga'   => ['tag', 'class'],
        'actor'   => ['area', 'birth_area', 'starsign', 'school', 'remarks', 'works', 'tag', 'class'],
        'website' => ['area', 'language', 'tag', 'class', 'remarks'],
        'topic'   => ['remarks', 'tag', 'type'],
    ];

    private function __construct()
    {
    }

    /**
     * @return array<string, string> data 键 => 列
     */
    public static function map(string $type): array
    {
        return self::MAP[$type];
    }

    /**
     * @return array<int, string> 本类型的新列
     */
    public static function columns(string $type): array
    {
        return array_values(self::MAP[$type] ?? []);
    }

    /**
     * 参与账本哈希的属性：本 issue 新列为空串时从哈希里拿掉。这样改动前已迁移的站点（账本哈希里没有这些列、目标行新列为空）
     * 重跑时哈希不变，不会被「目标已被修改」拦下；新列有值或站长改过时照常参与比对。
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    public static function forHash(string $type, array $attributes): array
    {
        foreach (self::columns($type) as $column) {
            if (($attributes[$column] ?? null) === '') {
                unset($attributes[$column]);
            }
        }

        return $attributes;
    }

    /** 本类型该列属于 v10 过滤子集时去标签，否则原样（`ContentI18nStep` 逐字段处理时用）。 */
    public static function strip(string $type, string $column, string $value): string
    {
        return in_array($column, self::STRIP[$type] ?? [], true) ? strip_tags($value) : $value;
    }

    /**
     * 从 data JSON 里取出本类型的新列（缺的键为空串），已去标签、截断。
     *
     * @param array<mixed> $decoded
     *
     * @return array<string, string>
     */
    public static function extract(string $type, array $decoded): array
    {
        $fields = array_fill_keys(self::columns($type), '');
        foreach (self::MAP[$type] as $key => $column) {
            if (!array_key_exists($key, $decoded)) {
                continue;
            }
            $value           = $decoded[$key];
            $value           = is_string($value) ? $value : (string) json_encode($value);
            $fields[$column] = mb_substr(self::strip($type, $column, $value), 0, self::MAX_LENGTH);
        }

        return $fields;
    }
}
