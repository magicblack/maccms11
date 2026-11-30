<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 详情页按当前语言叠加译文，照 v10 `mac_content_lang_overlay()`（`application/common.php:3899-3905`）：
 * 译文非空才覆盖，否则保留原文。`$tr` 为该语言的 `*_i18n` 行（默认语言或没有译文时为 null）。
 */
final class ContentI18nOverlay
{
    private function __construct()
    {
    }

    /** @param array<string, mixed>|null $tr */
    public static function text(?array $tr, string $field, string $original): string
    {
        $value = $tr[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : $original;
    }

    /**
     * 标签/扩展分类：v10 译文是逗号串（`vod_tag`），v11 详情输出名称列表——译文按英文逗号拆分、trim、去空后整体替换原列表。
     *
     * @param array<string, mixed>|null $tr
     * @param array<int, string>        $original
     *
     * @return array<int, string>
     */
    public static function names(?array $tr, string $field, array $original): array
    {
        $value = $tr[$field] ?? null;
        if (!is_string($value) || $value === '') {
            return $original;
        }
        $names = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $name): bool => $name !== ''));

        return $names === [] ? $original : $names;
    }
}
