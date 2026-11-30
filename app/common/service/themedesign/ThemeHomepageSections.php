<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

/**
 * 主题设计器「首页板块」（`homepage.sections`）→ 内建 default 首页的渲染计划。纯函数。
 *
 * v10 前台从未读取 `sections`（`application/common.php:2541 mac_td_section()` 没有调用方），设计器里的开关与排序
 * 发布后不生效；作者 2026-10-13 裁定 v11 让它生效（偏离类别：v10 明显 bug）。
 *
 * - 目录键 → default 首页板块见 {@see self::DEFAULT_ORDER}；设计器目录仅暴露 {@see ThemeDesignSanitizer::EFFECTIVE_SECTION_KEYS}；
 *   历史键 `rank_week` / `website_list` / `gbook_list` 与 `custom_*` 在 default 无对应板块，plan 时忽略。
 * - `hero`（整宽首屏轮播，在 `home-detail` 容器外）只受开关控制、不参与排序。
 * - 以 `@` 开头的是没有目录键的固定内容，跟在 {@see self::FIXED_AFTER} 的锚点板块后面；锚点被关掉或省略时追加到末尾。
 * - `sections` 为空或等于出厂默认（effective 键全开，或历史 11 键全开）视为未配置：每次发布都会把出厂默认写进
 *   `theme-design.json`，而目录顺序与 default 主题版面不同，不这样处理任何一次发布都会把首页重排。
 * - 否则只渲染 `enabled` 的键、按数组顺序；数组里省略的键不渲染（v10 `ThemeDesign.php:1194`「omit them」）。
 */
final class ThemeHomepageSections
{
    /** default 首页 `home-detail` 内的板块默认顺序（即 `index.twig` 改造前的版面）。 */
    public const DEFAULT_ORDER = [
        'vod_hot', 'topic_list', '@ad_icon1', 'vod_latest', 'manga_list', 'art_list',
        '@ad_all', '@actor', 'live_list', 'rank_modules',
    ];

    /** @var array<string, list<string>> */
    private const FIXED_AFTER = [
        'topic_list' => ['@ad_icon1'],
        'art_list'   => ['@ad_all', '@actor'],
    ];

    /**
     * @param mixed $sections 草稿或 `theme-design.json` 里的 `homepage.sections`（未消毒）
     *
     * @return array{hero: bool, order: list<string>}
     */
    public static function plan(mixed $sections): array
    {
        $list = is_array($sections) ? ThemeDesignSanitizer::sanitizeHomepageSections($sections) : [];
        if ($list === [] || self::isFactoryDefault($list)) {
            return ['hero' => true, 'order' => self::DEFAULT_ORDER];
        }

        $hero   = false;
        $order  = [];
        $placed = [];
        foreach ($list as $section) {
            if ($section['enabled'] !== true) {
                continue;
            }
            $key = (string) $section['key'];
            if ($key === 'hero') {
                $hero = true;

                continue;
            }
            if (!in_array($key, self::DEFAULT_ORDER, true)) {
                continue;
            }
            $order[] = $key;
            foreach (self::FIXED_AFTER[$key] ?? [] as $fixed) {
                $order[]        = $fixed;
                $placed[$fixed] = true;
            }
        }
        foreach (self::DEFAULT_ORDER as $item) {
            if (str_starts_with($item, '@') && !isset($placed[$item])) {
                $order[] = $item;
            }
        }

        return ['hero' => $hero, 'order' => $order];
    }

    /** @param array<int, array<string, mixed>> $list */
    private static function isFactoryDefault(array $list): bool
    {
        // 现行出厂：仅 effective 键全开；亦认历史 11 键全开（升级前已发布的 theme-design.json）。
        foreach ([ThemeDesignSanitizer::EFFECTIVE_SECTION_KEYS, ThemeDesignSanitizer::SECTION_KEYS] as $keys) {
            if (count($list) !== count($keys)) {
                continue;
            }
            $match = true;
            foreach (array_values($list) as $i => $section) {
                if ($section['key'] !== $keys[$i] || $section['enabled'] !== true) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return true;
            }
        }

        return false;
    }
}
