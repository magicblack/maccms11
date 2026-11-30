<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\ThemePreset;

/**
 * 按页组件集合合并 CSS/JS（发布产物），减少前台首访请求数。
 *
 * 顺序与 {@see PageBuilderTwigPageCompiler} 多文件 emit 一致：
 * peers.css → peer_styles → 组件 id 升序的 style.css / script.js。
 * 缺失或空文件跳过。
 *
 * CSS 会递归内联相对路径 `@import`（合并后中段 `@import` 会被浏览器忽略）。
 * 合并包落在 `asset/css/pb-page-*.css`，须把各源文件内的相对 `url()` 重写为
 * 相对该目录的路径（指向 `page-builder-components/<id>/…`），否则前台图片 404。
 * http(s)/protocol-relative/data/`#`/根绝对路径保留原样。
 */
final class PageBuilderPageAssetBundler
{
    /** 合并包 CSS 在主题包内的目录（用于重写相对 url） */
    private const BUNDLE_CSS_DIR = 'asset/css';

    public static function routeSlug(string $route): string
    {
        $route = PageRegistry::normalizeRoute($route);
        $slug  = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $route));
        $slug  = trim($slug, '-');

        return $slug !== '' ? $slug : 'page';
    }

    public static function cssRelpath(string $route): string
    {
        return 'asset/css/pb-page-' . self::routeSlug($route) . '.css';
    }

    public static function jsRelpath(string $route): string
    {
        return 'asset/js/pb-page-' . self::routeSlug($route) . '.js';
    }

    /**
     * @param list<string> $componentIds 已含 peer 展开的组件 id
     *
     * @return array{css: string, js: string}
     */
    public static function build(array $componentIds): array
    {
        $ids = [];
        foreach ($componentIds as $id) {
            $id = (string) $id;
            if ($id !== '' && preg_match('/^[a-z0-9_-]+$/i', $id) === 1) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids, SORT_STRING);

        $catalog   = new PageBuilderKitCatalog();
        $dirs      = $catalog->discoverComponentDirs();
        $kitShared = PageBuilderKitPaths::kitRoot() . '/shared';

        $cssParts = [];
        $jsParts  = [];

        self::appendFile($cssParts, $kitShared . '/css/peers.css', 'peers.css');

        foreach ($catalog->peerStyleAssetsForComponents($ids) as $sharedAsset) {
            $abs = $kitShared . '/' . $sharedAsset;
            if (str_ends_with($sharedAsset, '.css')) {
                self::appendFile($cssParts, $abs, '_shared/' . $sharedAsset);
            } elseif (str_ends_with($sharedAsset, '.js')) {
                self::appendFile($jsParts, $abs, '_shared/' . $sharedAsset);
            }
        }

        foreach ($ids as $id) {
            $dir = $dirs[$id] ?? '';
            if ($dir === '') {
                continue;
            }
            self::appendFile($cssParts, $dir . '/style.css', $id . '/style.css');
            self::appendFile($jsParts, $dir . '/script.js', $id . '/script.js');
        }

        return [
            'css' => implode("\n\n", $cssParts),
            'js'  => implode("\n\n", $jsParts),
        ];
    }

    /**
     * Twig head：只引用本页合并包（pb-shell / member 共享样式仍由 layout 或其它 emit 负责）。
     */
    public static function emitBundleHeadTags(string $route): string
    {
        $css = self::cssRelpath($route);
        $js  = self::jsRelpath($route);

        return "<link rel=\"stylesheet\" href=\"{{ asset('" . $css . "') }}\">\n"
            . "<script src=\"{{ asset('" . $js . "') }}\" defer></script>\n";
    }

    /**
     * #2077 壳层常驻 CSS 合并包路径（layout 多条 link → 一条）。
     */
    public static function chromeCssRelpath(): string
    {
        return 'asset/css/pb-chrome.css';
    }

    /**
     * 合并 layout 常驻组件 CSS + pb-responsive（不含 peers；peers 在页包）。
     *
     * @param list<string> $extraComponentIds 如 np2 的 ads_grid
     */
    public static function buildChromeCss(array $extraComponentIds = []): string
    {
        $parts      = [];
        $responsive = ThemePreset::sharedStarterKitRoot() . '/asset/css/pb-responsive.css';
        self::appendFile($parts, $responsive, 'asset/css/pb-responsive.css');

        $ids = [
            'site_nav',
            'site_footer',
            'notify_bell',
            'auth_modals',
            'auth_form',
            'theme_ads',
        ];
        foreach ($extraComponentIds as $id) {
            $id = (string) $id;
            if ($id !== '' && preg_match('/^[a-z0-9_-]+$/i', $id) === 1) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        $dirs = (new PageBuilderKitCatalog())->discoverComponentDirs();
        foreach ($ids as $id) {
            $dir = $dirs[$id] ?? '';
            if ($dir === '') {
                continue;
            }
            self::appendFile($parts, $dir . '/style.css', $id . '/style.css');
        }

        return implode("\n\n", $parts);
    }

    /**
     * 发布时改写 layout：去掉已并入 pb-chrome 的 link，在 pb-shell 后插入合并包。
     */
    public static function rewriteLayoutChromeLinks(string $twig): string
    {
        $paths = [
            'asset/css/pb-responsive.css',
            'page-builder-components/site_nav/style.css',
            'page-builder-components/site_footer/style.css',
            'page-builder-components/notify_bell/style.css',
            'page-builder-components/auth_modals/style.css',
            'page-builder-components/auth_form/style.css',
            'page-builder-components/theme_ads/style.css',
            'page-builder-components/ads_grid/style.css',
        ];
        foreach ($paths as $path) {
            $quoted = preg_quote($path, '#');
            $twig   = preg_replace(
                '#<link\s+rel="stylesheet"\s+href="\{\{\s*maccms\.path_tpl\s*\}\}' . $quoted . '(?:\?[^"]*)?"\s*/?>\s*\n?#',
                '',
                $twig
            ) ?? $twig;
        }

        if (str_contains($twig, 'asset/css/pb-chrome.css')) {
            return $twig;
        }

        $chromeLink = '<link rel="stylesheet" href="{{ maccms.path_tpl }}' . self::chromeCssRelpath() . '">' . "\n";
        $replaced   = preg_replace(
            '#(<link\s+rel="stylesheet"\s+href="\{\{\s*maccms\.path_tpl\s*\}\}asset/css/pb-shell\.css[^"]*"\s*/?>\s*\n)#',
            '$1' . $chromeLink,
            $twig,
            1
        );

        return is_string($replaced) ? $replaced : $twig;
    }

    /**
     * @param list<string> $parts
     */
    private static function appendFile(array &$parts, string $absPath, string $label): void
    {
        if (!is_file($absPath)) {
            return;
        }
        $raw = file_get_contents($absPath);
        if ($raw === false || $raw === '') {
            return;
        }
        if (str_ends_with(strtolower($absPath), '.css')) {
            $packRel = self::packRelpathForCssLabel($label, $absPath);
            $raw     = self::loadCssFile($absPath, $packRel, [$absPath => true]);
        }
        $parts[] = '/* ' . $label . " */\n" . $raw;
    }

    /**
     * 读入单个 CSS：先按本文件包内位置重写相对 url，再递归内联 @import（子文件各自重写）。
     *
     * @param array<string, true> $seen
     */
    private static function loadCssFile(string $absPath, string $packRelpath, array $seen): string
    {
        $raw = file_get_contents($absPath);
        if ($raw === false || $raw === '') {
            return '';
        }

        $packDir = dirname(str_replace('\\', '/', $packRelpath));
        // 先抠出 @import，避免 rewrite 改掉 import 相对路径
        $imports = [];
        $pattern = '/@import\s+(?:url\s*\(\s*)?[\'"]([^\'"]+)[\'"]\s*\)?\s*;/i';
        $body    = (string) preg_replace_callback(
            $pattern,
            static function (array $m) use (&$imports): string {
                $imports[] = $m;

                return '/*__PB_IMPORT_' . (count($imports) - 1) . '__*/';
            },
            $raw
        );
        $body = self::rewriteCssUrls($body, $packDir);

        $baseDir = dirname($absPath);
        foreach ($imports as $i => $m) {
            $placeholder = '/*__PB_IMPORT_' . $i . '__*/';
            $href        = $m[1];
            if (preg_match('#^(https?:|//|data:)#i', $href) === 1) {
                $body = str_replace($placeholder, $m[0], $body);
                continue;
            }

            $rel    = (string) preg_replace('/[?#].*$/', '', $href);
            $target = self::resolveCssImportPath($baseDir, $rel);
            if ($target === null) {
                $body = str_replace($placeholder, '/* unresolved @import: ' . $href . " */\n", $body);
                continue;
            }
            if (isset($seen[$target])) {
                $body = str_replace($placeholder, '/* circular @import skipped: ' . $href . " */\n", $body);
                continue;
            }

            $childPack = self::packRelpathFromAbs($target);
            if ($childPack === null) {
                $body = str_replace($placeholder, '/* unresolved @import pack path: ' . $href . " */\n", $body);
                continue;
            }

            $seen[$target] = true;
            $inlined       = self::loadCssFile($target, $childPack, $seen);
            $body          = str_replace(
                $placeholder,
                "/* inlined @import: {$href} */\n" . rtrim($inlined) . "\n",
                $body
            );
        }

        return $body;
    }

    /**
     * build() 传入的 label → 主题包内相对路径。
     */
    private static function packRelpathForCssLabel(string $label, string $absPath): string
    {
        $fromAbs = self::packRelpathFromAbs($absPath);
        if ($fromAbs !== null) {
            return $fromAbs;
        }

        $relRoot = PageBuilderKitPaths::themeComponentsRel();
        if ($label === 'peers.css') {
            return $relRoot . '/_shared/css/peers.css';
        }
        if (str_starts_with($label, '_shared/')) {
            return $relRoot . '/' . $label;
        }

        return $relRoot . '/' . $label;
    }

    /**
     * kit 绝对路径 → 发布包内相对路径（`page-builder-components/...`）。
     */
    private static function packRelpathFromAbs(string $absPath): ?string
    {
        $abs  = str_replace('\\', '/', $absPath);
        $real = realpath($abs);
        if ($real !== false) {
            $abs = str_replace('\\', '/', $real);
        }

        $kitRoot = str_replace('\\', '/', PageBuilderKitPaths::kitRoot());
        $shared  = $kitRoot . '/shared';
        $relRoot = PageBuilderKitPaths::themeComponentsRel();

        if (str_starts_with($abs, $shared . '/')) {
            return $relRoot . '/_shared/' . substr($abs, strlen($shared) + 1);
        }

        static $dirCache = null;
        if ($dirCache === null) {
            $dirCache = (new PageBuilderKitCatalog())->discoverComponentDirs();
        }
        foreach ($dirCache as $id => $dir) {
            $dir     = str_replace('\\', '/', $dir);
            $dirReal = realpath($dir);
            if ($dirReal !== false) {
                $dir = str_replace('\\', '/', $dirReal);
            }
            if (str_starts_with($abs, $dir . '/')) {
                return $relRoot . '/' . $id . '/' . substr($abs, strlen($dir) + 1);
            }
        }

        return null;
    }

    /**
     * 把相对 url(...) 重写成相对 {@see BUNDLE_CSS_DIR} 的路径。
     */
    private static function rewriteCssUrls(string $css, string $packCssDir): string
    {
        return (string) preg_replace_callback(
            '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
            static function (array $m) use ($packCssDir): string {
                $quote = $m[1];
                $url   = trim($m[2]);
                if ($url === '' || preg_match('~^(data:|https?:|//|#|/)~i', $url) === 1) {
                    return $m[0];
                }

                $pathPart = $url;
                $suffix   = '';
                if (preg_match('/^([^?#]+)([?#].*)$/', $url, $um) === 1) {
                    $pathPart = $um[1];
                    $suffix   = $um[2];
                }

                $resolved = self::normalizeFsPath($packCssDir . '/' . $pathPart);
                // 去掉开头多余的 /
                $resolved = ltrim($resolved, '/');
                $rel      = self::relativePath(self::BUNDLE_CSS_DIR, $resolved);

                return 'url(' . $quote . $rel . $suffix . $quote . ')';
            },
            $css
        );
    }

    /**
     * 计算从 $fromDir 到 $toPath 的相对路径（二者均为包内正斜杠路径）。
     */
    private static function relativePath(string $fromDir, string $toPath): string
    {
        $from = array_values(array_filter(
            explode('/', self::normalizeFsPath($fromDir)),
            static fn (string $s): bool => $s !== ''
        ));
        $to = array_values(array_filter(
            explode('/', self::normalizeFsPath($toPath)),
            static fn (string $s): bool => $s !== ''
        ));

        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return str_repeat('../', count($from)) . implode('/', $to);
    }

    /**
     * 解析相对 @import；主题侧 `../_shared/...` 在 kit 组件目录下不存在时回落到 kit/shared。
     */
    private static function resolveCssImportPath(string $baseDir, string $rel): ?string
    {
        $rel = str_replace('\\', '/', $rel);
        if ($rel === '') {
            return null;
        }

        $joined = self::normalizeFsPath($baseDir . '/' . $rel);
        if (is_file($joined)) {
            $real = realpath($joined);

            return $real !== false ? $real : $joined;
        }

        if (preg_match('#(?:^|/)_shared/(.+)$#', $rel, $m) === 1) {
            $alt = PageBuilderKitPaths::kitRoot() . '/shared/' . $m[1];
            if (is_file($alt)) {
                $real = realpath($alt);

                return $real !== false ? $real : $alt;
            }
        }

        return null;
    }

    private static function normalizeFsPath(string $path): string
    {
        $path     = str_replace('\\', '/', $path);
        $parts    = [];
        $absolute = str_starts_with($path, '/');
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }

        $out = implode('/', $parts);

        return $absolute ? '/' . $out : $out;
    }
}
