<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\pagebuilder\PageBuilderKitPaths;
use app\common\service\pagebuilder\PageRegistry;

/**
 * Page Builder 版式预设（v10 `ThemePreset` 子集，源码在 `page-builder-kit/presets/`）。
 */
final class ThemePreset
{
    public const DEFAULT_ID = 'preset-clean';

    /** @var list<string> */
    private const CATALOG = ['preset-clean', 'preset-sidebar', 'preset-np2'];

    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /**
     * @return list<string>
     */
    public static function catalog(): array
    {
        return self::CATALOG;
    }

    public static function normalizeId(string $id): string
    {
        $id = strtolower(trim($id));
        if ($id === '' || !in_array($id, self::CATALOG, true)) {
            return self::DEFAULT_ID;
        }

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function load(string $id): ?array
    {
        $id = self::normalizeId($id);
        if (isset(self::$cache[$id])) {
            return self::$cache[$id];
        }

        $file = self::presetsRoot() . '/' . $id . '/preset.json';
        if (!is_file($file)) {
            return null;
        }

        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        if (empty($decoded['id'])) {
            $decoded['id'] = $id;
        }

        self::$cache[$id] = $decoded;

        return $decoded;
    }

    public static function presetsRoot(): string
    {
        return PageBuilderKitPaths::kitRoot() . '/presets';
    }

    /** @return string 绝对路径：v10 `template/_shared/starter` → kit `presets/_shared/starter` */
    public static function sharedStarterKitRoot(): string
    {
        return self::presetsRoot() . '/_shared/starter';
    }

    /** @return string 绝对路径：v10 `kit/presets/preset-np2/starter/` */
    public static function np2KitStarterDir(): string
    {
        return self::presetsRoot() . '/preset-np2/starter';
    }

    public static function swatchFor(string $presetId): string
    {
        $presetId = self::normalizeId($presetId);
        if ($presetId === 'preset-sidebar') {
            return 'nav';
        }
        if ($presetId === 'preset-np2') {
            return 'np2';
        }

        return 'clean';
    }

    public static function defaultSchemeForPreset(string $presetId): string
    {
        $preset = self::load($presetId);
        if ($preset === null || empty($preset['default_scheme'])) {
            return 'indigo';
        }

        return (string) $preset['default_scheme'];
    }

    public static function shellModeFor(string $presetId): string
    {
        $preset = self::load($presetId);
        $mode   = is_array($preset) ? strtolower(trim((string) ($preset['shell_mode'] ?? ''))) : '';

        return $mode !== '' ? $mode : 'thin';
    }

    /**
     * preset.json `scaffold` 开关（对齐 v10 `ThemePreset::scaffoldFlags`）。
     *
     * @return array{
     *     list_sidebar_rank: bool,
     *     detail_sidebar_rank: bool,
     *     home_sidebar_rank: bool,
     *     shell_left_nav: bool,
     *     site_header_chrome: string,
     *     hide_pb_footer: bool,
     *     hide_pb_bottom_nav: bool,
     *     use_np2_tabbar: bool,
     *     manga_home_spotlight_show_hero: bool
     * }
     */
    public static function scaffoldFlags(string $presetId): array
    {
        $preset = self::load($presetId);
        if ($preset === null || !isset($preset['scaffold']) || !is_array($preset['scaffold'])) {
            return self::normalizeScaffold([]);
        }

        return self::normalizeScaffold($preset['scaffold']);
    }

    /**
     * @param array<string, mixed> $scaffold
     *
     * @return array{
     *     list_sidebar_rank: bool,
     *     detail_sidebar_rank: bool,
     *     home_sidebar_rank: bool,
     *     shell_left_nav: bool,
     *     site_header_chrome: string,
     *     hide_pb_footer: bool,
     *     hide_pb_bottom_nav: bool,
     *     use_np2_tabbar: bool,
     *     manga_home_spotlight_show_hero: bool
     * }
     */
    private static function normalizeScaffold(array $scaffold): array
    {
        // 照 v10 `ThemePreset::normalizeScaffold:811` 的全部键（PR #1026 审核：原移植漏了后五个，
        // preset-np2 的 `hide_pb_bottom_nav` 等配置因此在编译时永远不生效）。
        $chrome = isset($scaffold['site_header_chrome']) && is_scalar($scaffold['site_header_chrome'])
            ? trim((string) $scaffold['site_header_chrome']) : 'site_nav';
        if ($chrome !== 'app_top_chrome') {
            $chrome = 'site_nav';
        }

        return [
            'list_sidebar_rank'              => !empty($scaffold['list_sidebar_rank']),
            'detail_sidebar_rank'            => !empty($scaffold['detail_sidebar_rank']),
            'home_sidebar_rank'              => !empty($scaffold['home_sidebar_rank']),
            'shell_left_nav'                 => !empty($scaffold['shell_left_nav']),
            'site_header_chrome'             => $chrome,
            'hide_pb_footer'                 => !empty($scaffold['hide_pb_footer']),
            'hide_pb_bottom_nav'             => !empty($scaffold['hide_pb_bottom_nav']),
            'use_np2_tabbar'                 => !empty($scaffold['use_np2_tabbar']),
            'manga_home_spotlight_show_hero' => array_key_exists('manga_home_spotlight_show_hero', $scaffold)
                ? !empty($scaffold['manga_home_spotlight_show_hero'])
                : true,
        ];
    }

    public static function mergeShellCssContent(string $presetId): ?string
    {
        $presetId = self::normalizeId($presetId);
        $base     = self::presetsRoot() . '/_shared/pb-shell-base.css';
        $preset   = self::presetsRoot() . '/' . $presetId . '/pb-shell.css';
        if (!is_file($base) || !is_file($preset)) {
            return null;
        }

        $css = (string) file_get_contents($base);
        $css .= "\n/* preset: {$presetId} */\n";
        $css .= (string) file_get_contents($preset);

        return $css;
    }

    /**
     * @return array<string, mixed>|null 首页种子 page 树（未消毒）
     */
    public static function readHomepageSeed(string $presetId): ?array
    {
        $presetId = self::normalizeId($presetId);
        $file     = self::presetsRoot() . '/' . $presetId . '/homepage.json';
        if (!is_file($file)) {
            $file = self::presetsRoot() . '/default-homepage.json';
        }
        if (!is_file($file)) {
            return null;
        }

        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 单页种子路径：presets/{preset}/{route-slug}.json → presets/_shared/{route-slug}.json
     */
    public static function routeSeedFile(string $route, string $presetId = ''): string
    {
        $route = PageRegistry::normalizeRoute($route);
        if ($route === '') {
            return '';
        }
        $slug     = str_replace('/', '-', $route);
        $presetId = self::normalizeId($presetId);
        if ($presetId !== '') {
            $file = self::presetsRoot() . '/' . $presetId . '/' . $slug . '.json';
            if (is_file($file)) {
                return $file;
            }
        }
        $shared = self::presetsRoot() . '/_shared/' . $slug . '.json';

        return is_file($shared) ? $shared : '';
    }

    /**
     * @return array<string, mixed>|null 单页 PB 种子（未消毒）
     */
    public static function readRouteSeed(string $route, string $presetId = ''): ?array
    {
        $file = self::routeSeedFile($route, $presetId);
        if ($file === '') {
            return null;
        }
        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function presetsForApi(string $currentPresetId): array
    {
        $current = self::normalizeId($currentPresetId);
        $out     = [];
        foreach (self::catalog() as $id) {
            if (self::load($id) === null) {
                continue;
            }
            $slug    = str_replace('-', '_', (string) preg_replace('/^preset-/', '', $id));
            $label   = lang('theme_design.preset.' . $slug);
            $descKey = 'theme_design.preset.' . $slug . '_desc';
            $desc    = lang($descKey);
            if ($desc === $descKey) {
                $desc = '';
            }
            $out[] = [
                'id'       => $id,
                'label'    => $label,
                'desc'     => $desc,
                'swatch'   => self::swatchFor($id),
                'selected' => $id === $current,
            ];
        }

        return $out;
    }
}
