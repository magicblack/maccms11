<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 页脚 region 规范为 site_footer + bottom_nav（对齐 v10）。
 * 用于 preset 种子 / 脚手架 / 发布编译写入 twig，不在 layout 运行时硬编码。
 */
final class PageBuilderFooterNormalizer
{
    /** @var list<array{id: string, label: string, href: string, icon: string}> */
    private const DEFAULT_BOTTOM_NAV_ITEMS = [
        ['id' => 'home', 'label' => '首页', 'href' => '', 'icon' => 'home'],
        ['id' => 'video', 'label' => '视频', 'href' => '', 'icon' => 'video'],
        ['id' => 'novel', 'label' => '小说', 'href' => '', 'icon' => 'book'],
        ['id' => 'manga', 'label' => '漫画', 'href' => '', 'icon' => 'manga'],
        ['id' => 'me', 'label' => '会员', 'href' => '', 'icon' => 'user'],
    ];

    /**
     * @param array<mixed>         $blocks 元素未必是数组
     * @param array<string, mixed> $opts   copyright, logo, hide_bottom_nav
     *
     * @return list<array<string, mixed>>
     */
    public static function normalizeFooterBlocks(array $blocks, array $opts = []): array
    {
        $saved = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || empty($block['component'])) {
                continue;
            }
            $saved[(string) $block['component']] = $block;
        }

        $footerBlock = $saved['site_footer'] ?? null;
        $out         = [self::normalizeSiteFooter(is_array($footerBlock) ? $footerBlock : null, $opts)];

        if (empty($opts['hide_bottom_nav'])) {
            $bottom = $saved['bottom_nav'] ?? null;
            $props  = is_array($bottom) && isset($bottom['props']) && is_array($bottom['props']) ? $bottom['props'] : [];
            $out[]  = ['component' => 'bottom_nav', 'props' => self::normalizeBottomNavProps($props)];
        }

        return $out;
    }

    /**
     * @param array<mixed>|null    $footer
     * @param array<string, mixed> $opts
     *
     * @return array<string, mixed>
     */
    private static function normalizeSiteFooter(?array $footer, array $opts): array
    {
        $defaults = [
            'variant'      => 'default',
            'copyright'    => '',
            'show_nav'     => true,
            'show_friends' => true,
            'logo'         => '',
        ];
        if (isset($opts['copyright']) && trim((string) $opts['copyright']) !== '') {
            $defaults['copyright'] = trim((string) $opts['copyright']);
        }
        if (isset($opts['logo']) && trim((string) $opts['logo']) !== '') {
            $defaults['logo'] = trim((string) $opts['logo']);
        }

        if ($footer === null || empty($footer['component']) || (string) $footer['component'] !== 'site_footer') {
            return ['component' => 'site_footer', 'props' => $defaults];
        }

        $props = isset($footer['props']) && is_array($footer['props']) ? $footer['props'] : [];
        foreach ($defaults as $k => $v) {
            if (!array_key_exists($k, $props) || $props[$k] === '' || $props[$k] === null) {
                $props[$k] = $v;
            }
        }

        return ['component' => 'site_footer', 'props' => $props];
    }

    /**
     * @param array<mixed> $props
     *
     * @return array<string, mixed>
     */
    private static function normalizeBottomNavProps(array $props): array
    {
        $items = isset($props['items']) && is_array($props['items']) ? $props['items'] : [];
        if ($items === []) {
            $props['items'] = self::DEFAULT_BOTTOM_NAV_ITEMS;

            return $props;
        }

        $icons = ['home', 'video', 'book', 'manga', 'user', 'grid', 'compass'];
        $out   = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $icon = trim((string) ($row['icon'] ?? 'home'));
            if (!in_array($icon, $icons, true)) {
                $icon = 'home';
            }
            $out[] = [
                'id'    => $id,
                'label' => trim((string) ($row['label'] ?? '')),
                'href'  => trim((string) ($row['href'] ?? '')),
                'icon'  => $icon,
            ];
        }

        if ($out === []) {
            $props['items'] = self::DEFAULT_BOTTOM_NAV_ITEMS;
        } else {
            $props['items'] = $out;
        }

        return $props;
    }
}
