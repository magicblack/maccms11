<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\TemplateFilePathGuard;
use app\common\service\template\TemplatePackageService;
use app\common\util\ThemePreset;

/**
 * 将 Page Builder 编译产物写入磁盘。
 *
 * - **发布**：{@see PageBuilderService::publishArtifacts()} 返回内容，由 `TemplatePackageService` 写入对象存储（权威模板）。
 * - **预览**：仅写入物化目录下的 {@see self::PREVIEW_OVERLAY_SUBDIR}，不得覆盖 S3 镜像中的已发布 twig/组件。
 */
final class PageBuilderPackOverlay
{
    /** 主题设计预览 overlay 子目录（相对物化包根）；与已发布文件隔离，避免前台请求污染线上镜像。 */
    public const PREVIEW_OVERLAY_SUBDIR = '.pb-preview-overlay';

    /** PB layout 壳在 base.twig / chrome 中硬编码引用，预览 overlay 须一并物化。 */
    private const LAYOUT_SHELL_COMPONENTS = [
        'site_nav',
        'site_footer',
        'bottom_nav',
        'notify_bell',
        'auth_modals',
        'auth_form',
        'auth_page',
        'pay_shell',
        // #1480：layout/base.twig 固定 include 的 bottom/double/sitejs 广告位
        'theme_ads',
    ];

    /**
     * 未经 PB 路由编译的 T0 固定页：发布时仍打 pb-page 合并包并改写 head。
     * key = 包内 twig 相对路径；components 与 starter head 里挂的组件一致（peers 由 bundler 自动加）。
     *
     * @var array<string, array{route: string, components: list<string>}>
     */
    private const T0_PAGE_ASSET_BUNDLES = [
        'html/vod/last.twig' => [
            'route'      => 'vod/last',
            'components' => [
                'site_nav', 'notify_bell', 'header_decor', 'channel_strip',
                'vod_list', 'site_footer', 'bottom_nav',
            ],
        ],
        'html/map/index.twig' => [
            'route'      => 'map/index',
            'components' => [
                'site_nav', 'notify_bell', 'header_decor', 'channel_strip',
                'site_map', 'site_footer', 'bottom_nav',
            ],
        ],
    ];

    /**
     * @param array<string, string> $files relpath => content
     */
    public function writeFiles(string $packRoot, array $files): void
    {
        $root = rtrim($packRoot, '/\\');
        foreach ($files as $relpath => $content) {
            $relpath = str_replace('\\', '/', $relpath);
            if (!TemplateFilePathGuard::isSafeRelpath($relpath)) {
                continue;
            }
            $target = $root . '/' . $relpath;
            $dir    = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }
            file_put_contents($target, $content);
        }
    }

    /**
     * @param array<string, mixed> $cfg 完整草稿
     *
     * @return array<string, string> relpath => content
     */
    public function buildArtifactFiles(
        string $packName,
        array $cfg,
        PageBuilderHomepageSanitizer $homepage,
        PageBuilderKitSync $sync,
        PageBuilderTwigPageCompiler $compiler,
        bool $previewMarkers,
        string $packRoot = '',
        string $compileRoute = 'index/index',
    ): array {
        $routeFiles = $this->buildRouteArtifactFiles(
            $packName,
            $cfg,
            $homepage,
            $sync,
            $compiler,
            $previewMarkers,
            $packRoot,
            PageRegistry::normalizeRoute($compileRoute),
        );
        if ($routeFiles === []) {
            return [];
        }

        $presetId = $this->presetIdFromConfig($cfg);
        $files    = $routeFiles;
        $files    = array_merge($files, $this->shellAndPresetAssets($sync, $presetId, $previewMarkers));

        return $files;
    }

    /**
     * 发布 / preset_reset：全 kit + 全部可编辑路由编译产物（v10 `compile_pages: true`）。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array<string, string>
     */
    public function buildPublishArtifactFiles(
        string $packName,
        array $cfg,
        PageBuilderHomepageSanitizer $homepage,
        PageBuilderKitSync $sync,
        PageBuilderTwigPageCompiler $compiler,
        ?TemplatePackageService $packages = null,
    ): array {
        $files = $sync->collectAllKitFiles();

        $presetId = $this->presetIdFromConfig($cfg);
        $scaffold = new PageScaffolder();

        /** @var array<int, string> $typeIndexTwigsByMid */
        $typeIndexTwigsByMid = [];

        foreach (PageRegistry::routes() as $meta) {
            $route = $meta['route'];
            if ($route === '' || !PageRegistry::shouldPublishCompileRoute($route)) {
                continue;
            }
            $routeFiles = $this->buildRouteArtifactFiles(
                $packName,
                $cfg,
                $homepage,
                $sync,
                $compiler,
                false,
                '',
                $route,
                $scaffold,
                $typeIndexTwigsByMid,
            );
            $files = array_merge($files, $routeFiles);
        }

        $typeIndexMerged = PageBuilderTwigPageCompiler::mergeTypeIndexTwigsByMid($typeIndexTwigsByMid);
        if ($typeIndexMerged !== '') {
            $files['html/type/index.twig'] = $typeIndexMerged;
        }

        $this->applyT0PageAssetBundles($files, $packName, $packages);

        $resolvedPreset = ThemePreset::normalizeId($presetId !== '' ? $presetId : ThemePreset::DEFAULT_ID);
        $shellCss       = ThemePreset::mergeShellCssContent($resolvedPreset);
        if ($shellCss !== null) {
            $files['asset/css/pb-shell.css'] = $shellCss;
        }

        $layoutBase = $this->readSkeletonLayoutBase($resolvedPreset);
        if ($layoutBase !== null) {
            $files['html/layout/base.twig'] = $layoutBase;
        }
        $layoutAuth = $this->readSkeletonLayoutAuth($resolvedPreset);
        if ($layoutAuth !== null) {
            $files['html/layout/auth.twig'] = $layoutAuth;
        }

        // Phase 2 / #2077：壳层常驻 CSS → pb-chrome.css，并改写 layout 引用
        $chromeExtra                                            = $resolvedPreset === 'preset-np2' ? ['ads_grid'] : [];
        $files[PageBuilderPageAssetBundler::chromeCssRelpath()] = PageBuilderPageAssetBundler::buildChromeCss($chromeExtra);
        if (isset($files['html/layout/base.twig'])) {
            $files['html/layout/base.twig'] = PageBuilderPageAssetBundler::rewriteLayoutChromeLinks(
                $files['html/layout/base.twig']
            );
        }
        if (isset($files['html/layout/auth.twig'])) {
            $files['html/layout/auth.twig'] = PageBuilderPageAssetBundler::rewriteLayoutChromeLinks(
                $files['html/layout/auth.twig']
            );
        }

        // Phase 2 / #2077：只压发布落盘的 css/js；失败 fail-soft 保留原文
        $minified = PageBuilderAssetMinifier::minifyPublishFiles($files);
        if ($minified['skipped'] !== []) {
            $sample = array_slice($minified['skipped'], 0, 20);
            $more   = count($minified['skipped']) > 20
                ? ' …(+' . (count($minified['skipped']) - 20) . ')'
                : '';
            error_log(
                '[PageBuilderPackOverlay] minify skipped '
                . count($minified['skipped']) . ' file(s): '
                . implode(', ', $sample) . $more
            );
        }

        return $minified['files'];
    }

    /**
     * 给 T0 页写入 pb-page 合并包，仅替换包所涵盖的标准资源标签。
     * 优先读取当前主题版本；页面不存在时才从 shared starter 回退。
     *
     * @param array<string, string> $files
     */
    private function applyT0PageAssetBundles(array &$files, string $packName, ?TemplatePackageService $packages): void
    {
        $starterRoot = ThemePreset::sharedStarterKitRoot();
        foreach (self::T0_PAGE_ASSET_BUNDLES as $rel => $meta) {
            $twig = $files[$rel] ?? null;
            if ($packages !== null) {
                try {
                    $twig = $packages->readFile($packName, $rel)['content'];
                } catch (ApiException $e) {
                    // 首次创建主题时目标目录尚未登记，亦无既有页面。
                    if (!in_array($e->code(), [ErrorCode::NotFound, ErrorCode::TemplateInvalid], true)) {
                        throw $e;
                    }
                }
            }
            if ($twig === null) {
                $abs = rtrim($starterRoot, '/\\') . '/' . $rel;
                if (!is_file($abs)) {
                    continue;
                }
                $raw = file_get_contents($abs);
                if ($raw === false || $raw === '') {
                    continue;
                }
                $twig = $raw;
            }
            $head = PageBuilderTwigPageCompiler::extractTwigBlock($twig, 'head');
            if ($head === null) {
                continue;
            }

            // 只移除合并包已提供的标准标签，自定义 head 和 Twig 逻辑原样保留。
            $paths   = ['page-builder-components/_shared/css/peers.css'];
            $catalog = new PageBuilderKitCatalog();
            foreach ($catalog->peerStyleAssetsForComponents($meta['components']) as $asset) {
                $paths[] = 'page-builder-components/_shared/' . $asset;
            }
            foreach ($meta['components'] as $component) {
                $paths[] = 'page-builder-components/' . $component . '/style.css';
                $paths[] = 'page-builder-components/' . $component . '/script.js';
            }
            $paths[] = PageBuilderPageAssetBundler::cssRelpath($meta['route']);
            $paths[] = PageBuilderPageAssetBundler::jsRelpath($meta['route']);
            foreach ($paths as $path) {
                foreach (['{{ maccms.path_tpl }}' . $path, "{{ asset('" . $path . "') }}"] as $url) {
                    $tag = str_ends_with($path, '.css')
                        ? '<link rel="stylesheet" href="' . $url . '">'
                        : '<script src="' . $url . '" defer></script>';
                    $head = str_replace($tag, '', $head);
                }
            }
            $head = str_replace('{{ maccms.path_tpl }}asset/css/pb-t0.css', "{{ asset('asset/css/pb-t0.css') }}", $head);

            $bundle                                                         = PageBuilderPageAssetBundler::build($meta['components']);
            $files[PageBuilderPageAssetBundler::cssRelpath($meta['route'])] = $bundle['css'];
            $files[PageBuilderPageAssetBundler::jsRelpath($meta['route'])]  = $bundle['js'];

            $newHead = trim($head) . "\n"
                . PageBuilderPageAssetBundler::emitBundleHeadTags($meta['route']);
            $replaced = PageBuilderTwigPageCompiler::replaceTwigBlock($twig, 'head', rtrim($newHead));
            if ($replaced !== null) {
                $files[$rel] = $replaced;
            }
        }
    }

    /**
     * @param array<string, mixed> $cfg
     * @param array<int, string>|null $typeIndexTwigsByMid 发布全量按 mid 收集 type/index；null 为单路由预览直写
     * @param-out ($typeIndexTwigsByMid is null ? null : array<int, string>) $typeIndexTwigsByMid
     *
     * @return array<string, string>
     */
    private function buildRouteArtifactFiles(
        string $packName,
        array $cfg,
        PageBuilderHomepageSanitizer $homepage,
        PageBuilderKitSync $sync,
        PageBuilderTwigPageCompiler $compiler,
        bool $previewMarkers,
        string $packRoot,
        string $compileRoute,
        ?PageScaffolder $scaffolder = null,
        ?array &$typeIndexTwigsByMid = null,
    ): array {
        $compileRoute = PageRegistry::normalizeRoute($compileRoute);
        $page         = $homepage->extractPageForRoute($cfg, $compileRoute);
        if ($page === []) {
            $presetId = $this->presetIdFromConfig($cfg);
            $scaffolder ??= new PageScaffolder();
            $page = $scaffolder->defaultPageForRoute($compileRoute, $presetId, $packName);
        }
        if ($page === []) {
            return [];
        }

        if ($compileRoute === 'index/index') {
            $sanitized = $homepage->sanitizeHomepageStep(['page' => $page], null);
            $page      = is_array($sanitized['page'] ?? null) ? $sanitized['page'] : $page;
        } else {
            $page = $homepage->sanitizePbPage($compileRoute, $page);
        }

        if (PageRegistry::isImmersiveRoute($compileRoute)) {
            $regions         = isset($page['regions']) && is_array($page['regions']) ? $page['regions'] : [];
            $page['regions'] = PageRegistry::applyImmersivePageRegions($regions);
        }

        $themeDirForLayout = $packRoot !== ''
            ? rtrim($packRoot, '/\\') . '/'
            : ThemePreset::sharedStarterKitRoot() . '/';
        $layoutOpts = PageRegistry::layoutOptsForCompile($themeDirForLayout, $compileRoute, $page);

        // 正式发布：按页合并 CSS/JS；预览仍多文件（编辑热更更轻）。
        if (!$previewMarkers) {
            $layoutOpts['pb_asset_bundle'] = true;
        }

        $shellBlocks = [];
        foreach (self::LAYOUT_SHELL_COMPONENTS as $compId) {
            $shellBlocks[] = ['enabled' => true, 'component' => $compId];
        }
        $files = array_merge(
            $sync->collectFilesForBlocks($shellBlocks),
            $sync->collectFilesForPage($page),
        );

        if (!$previewMarkers) {
            $bundleBlocks                                                  = $compiler->collectBlocksForAssetBundle($page, $layoutOpts);
            $compIds                                                       = $compiler->resolveHeadComponentIds($bundleBlocks);
            $bundle                                                        = PageBuilderPageAssetBundler::build($compIds);
            $files[PageBuilderPageAssetBundler::cssRelpath($compileRoute)] = $bundle['css'];
            $files[PageBuilderPageAssetBundler::jsRelpath($compileRoute)]  = $bundle['js'];
        }

        $compiled = $compiler->compilePageForPack($packName, $compileRoute, $page, $previewMarkers, $layoutOpts);
        if ($compiled === '') {
            return [];
        }
        foreach (PageRegistry::runtimeTwigTemplatesForPbRoute($compileRoute) as $tplKey) {
            if ($tplKey === 'type/index' && $typeIndexTwigsByMid !== null) {
                if (!PageRegistry::isTypeListPbRoute($compileRoute)) {
                    continue;
                }
                $mid = PageRegistry::typeListMidForPbRoute($compileRoute);
                if ($mid !== null) {
                    // 同 mid 优先保留 show；若尚无则写入 type
                    $isShow = PageRegistry::isTypeListShowPbRoute($compileRoute);
                    if ($isShow || !isset($typeIndexTwigsByMid[$mid])) {
                        $typeIndexTwigsByMid[$mid] = $compiled;
                    }
                }
                continue;
            }
            $files['html/' . $tplKey . '.twig'] = $compiled;
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function presetIdFromConfig(array $cfg): string
    {
        if (!isset($cfg['attributes']) || !is_array($cfg['attributes'])) {
            return '';
        }

        return (string) ($cfg['attributes']['preset_id'] ?? '');
    }

    /**
     * @return array<string, string>
     */
    private function shellAndPresetAssets(PageBuilderKitSync $sync, string $presetId, bool $previewMarkers): array
    {
        $files = [];
        if ($presetId !== '') {
            $css = ThemePreset::mergeShellCssContent(ThemePreset::normalizeId($presetId));
            if ($css !== null) {
                $files['asset/css/pb-shell.css'] = $css;
            }
        }

        // ：点选桥不再写进 layout——预览 overlay 按主题共用，向导的只读实时预览与搭建器画布拿到的是同一份产物。
        // 桥改由 `ThemePreviewResolve` 只在 URL 带 `td_pb_edit=1`（搭建器画布）时运行时注入；layout 仍按原样写出（含 auth.twig）。
        if ($previewMarkers) {
            $layoutBase = $this->readSkeletonLayoutBase($presetId);
            if ($layoutBase !== null) {
                $files['html/layout/base.twig'] = $layoutBase;
            }
            $layoutAuth = $this->readSkeletonLayoutAuth($presetId);
            if ($layoutAuth !== null) {
                $files['html/layout/auth.twig'] = $layoutAuth;
            }
        }

        return $files;
    }

    private function readSkeletonLayoutBase(string $presetId): ?string
    {
        return $this->readSkeletonLayoutFile($presetId, 'base.twig');
    }

    private function readSkeletonLayoutAuth(string $presetId): ?string
    {
        return $this->readSkeletonLayoutFile($presetId, 'auth.twig');
    }

    private function readSkeletonLayoutFile(string $presetId, string $file): ?string
    {
        $presetId = $presetId !== '' ? ThemePreset::normalizeId($presetId) : ThemePreset::DEFAULT_ID;
        $path     = ThemePreset::sharedStarterKitRoot() . '/html/layout/' . $file;
        if ($presetId === 'preset-np2') {
            $np2Layout = ThemePreset::np2KitStarterDir() . '/html/layout/' . $file;
            if (is_file($np2Layout)) {
                $path = $np2Layout;
            }
        }
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);

        return $raw === false ? null : $raw;
    }
}
