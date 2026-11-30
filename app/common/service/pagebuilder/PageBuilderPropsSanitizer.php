<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\GbookText;

/**
 * 按 kit `component.json` 的 props 定义消毒 block props（B 段）。
 */
final class PageBuilderPropsSanitizer
{
    /**
     * @param array<mixed> $schema props 节 from component.json（键未必是字符串）
     * @param array<mixed> $props
     *
     * @return array<string, mixed>
     */
    public static function sanitize(array $schema, array $props): array
    {
        $out = [];
        foreach ($schema as $key => $def) {
            if (!is_string($key) || !is_array($def) || !array_key_exists($key, $props)) {
                continue;
            }
            $type      = (string) ($def['type'] ?? 'string');
            $sanitized = self::sanitizeOne($type, $def, $props[$key], $key);
            if ($sanitized !== null) {
                $out[$key] = $sanitized;
            }
        }

        // v10 pushCoverTraits：自定义宽高不在 component.json，但 macros 会读 ratio_w/h
        if (PageBuilderPropSchema::schemaHasCoverTraits($schema)) {
            foreach (['ratio_w', 'ratio_h'] as $rk) {
                if (!array_key_exists($rk, $props)) {
                    continue;
                }
                $n = (int) (is_scalar($props[$rk]) ? $props[$rk] : 0);
                if ($n < 0) {
                    $n = 0;
                }
                if ($n > 999) {
                    $n = 999;
                }
                $out[$rk] = $n;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $def
     */
    private static function sanitizeOne(string $type, array $def, mixed $value, string $propName = ''): mixed
    {
        if ($type === 'number') {
            $n   = (int) (is_scalar($value) ? $value : 0);
            $min = isset($def['min']) ? (int) $def['min'] : null;
            $max = isset($def['max']) ? (int) $def['max'] : null;
            if ($min !== null && $n < $min) {
                return null;
            }
            if ($max !== null && $n > $max) {
                return null;
            }
            if ($n <= 0 && ($min === null || $min > 0)) {
                return null;
            }

            return $n;
        }

        if ($type === 'boolean') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        if ($type === 'enum') {
            $values = $def['values'] ?? [];
            if (!is_array($values)) {
                return null;
            }
            $s = is_scalar($value) ? (string) $value : '';
            if ($s === '' && in_array('', $values, true)) {
                return '';
            }
            if (in_array($s, $values, true)) {
                return $s;
            }

            return null;
        }

        if ($type === 'category') {
            if (is_string($value) && $value === 'current') {
                return 'current';
            }
            $t = (int) (is_scalar($value) ? $value : 0);

            return $t >= 0 ? $t : null;
        }

        if ($type === 'array') {
            $trait = (string) ($def['trait'] ?? '');
            if ($trait === 'bottom_nav_items') {
                return self::sanitizeBottomNavItems($value);
            }
            if ($trait === 'ads_grid_items') {
                return self::sanitizeAdsGridItems($value);
            }

            return null;
        }

        $raw = is_scalar($value) ? (string) $value : '';
        $max = self::stringMaxLen($def, $propName);
        $s   = mb_substr(GbookText::filterXss($raw), 0, $max, 'UTF-8');

        return $s === '' ? null : $s;
    }

    /**
     * 图片 / URL 类字段需容纳 uploads/… 与 mac: 公网地址；普通文案仍限 200。
     *
     * @param array<string, mixed> $def
     */
    private static function stringMaxLen(array $def, string $propName = ''): int
    {
        $type  = strtolower((string) ($def['type'] ?? 'string'));
        $trait = strtolower((string) ($def['trait'] ?? ''));
        $name  = strtolower($propName);
        $blob  = $type . ' ' . $trait . ' ' . $name;
        if ($type === 'image'
            || str_contains($blob, 'image')
            || str_contains($blob, 'logo')
            || str_contains($blob, 'cover')
            || str_contains($blob, 'banner')
            || str_contains($blob, 'poster')
            || str_contains($blob, 'avatar')
            || str_contains($blob, 'url')
            || str_contains($blob, 'href')
            || str_contains($blob, 'src')) {
            return 2048;
        }

        return 200;
    }

    /**
     * @return list<array<string, string>>|null
     */
    private static function sanitizeBottomNavItems(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $icons = ['home', 'video', 'book', 'manga', 'user', 'grid', 'compass'];
        $out   = [];
        foreach ($value as $row) {
            if (!is_array($row) || count($out) >= 6) {
                continue;
            }
            // 整段白名单：含非法字符的 id（如 `<script>`）整行丢弃，避免 strip 后残留 `script`。
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '' || preg_match('/^[a-z0-9_\-]+$/i', $id) !== 1) {
                continue;
            }
            $label = mb_substr(GbookText::filterXss(trim((string) ($row['label'] ?? ''))), 0, 20, 'UTF-8');
            if ($label === '') {
                $label = '菜单';
            }
            $href = trim((string) ($row['href'] ?? ''));
            if ($href === '/') {
                $href = '';
            }
            $href = mb_substr(GbookText::filterXss($href), 0, 2048, 'UTF-8');
            $icon = trim((string) ($row['icon'] ?? 'home'));
            if (!in_array($icon, $icons, true)) {
                $icon = 'home';
            }
            $out[] = [
                'id'    => $id,
                'label' => $label,
                'href'  => $href,
                'icon'  => $icon,
            ];
        }

        return $out === [] ? null : $out;
    }

    /**
     * @return list<array<string, string>>|null
     */
    private static function sanitizeAdsGridItems(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $row) {
            if (!is_array($row) || count($out) >= 24) {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_\-]/i', '', trim((string) ($row['id'] ?? ''))) ?? '';
            if ($id === '') {
                $id = 'ad_' . (count($out) + 1);
            }
            $label = mb_substr(GbookText::filterXss(trim((string) ($row['label'] ?? ''))), 0, 100, 'UTF-8');
            $href  = mb_substr(GbookText::filterXss(trim((string) ($row['href'] ?? ''))), 0, 2048, 'UTF-8');
            $cover = mb_substr(GbookText::filterXss(trim((string) ($row['cover'] ?? ''))), 0, 2048, 'UTF-8');
            if ($label === '' && $href === '' && $cover === '') {
                continue;
            }
            $out[] = [
                'id'    => $id,
                'label' => $label,
                'href'  => $href,
                'cover' => $cover,
            ];
        }

        return $out === [] ? null : $out;
    }
}
