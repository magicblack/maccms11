<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 将 page JSON（regions + slots）编译为完整 *.twig（对齐 v10 TwigPageCompiler 预展开路径）。
 *
 * L2 首版：index/index + section / filmstrip_layout / columns / 叶子组件。
 */
final class PageBuilderTwigPageCompiler
{
    private string $packName = 'default';

    private bool $previewMarkers = false;

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     */
    public function compileIndexPage(string $packName, array $page, bool $previewMarkers = false, array $layoutOpts = []): string
    {
        return $this->compilePageForPack($packName, 'index/index', $page, $previewMarkers, $layoutOpts);
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     */
    public function compilePageForPack(
        string $packName,
        string $route,
        array $page,
        bool $previewMarkers = false,
        array $layoutOpts = [],
    ): string {
        $this->packName = $this->sanitizePackName($packName);

        return $this->compilePageTwig($route, $page, $previewMarkers, $layoutOpts);
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     */
    public function compilePageTwig(string $route, array $page, bool $previewMarkers = false, array $layoutOpts = []): string
    {
        $route = $this->normalizeRoute($route);

        $this->previewMarkers = $previewMarkers;

        $page       = $this->normalizePageDefinition($page);
        $layoutOpts = $this->resolveLayoutOpts($page, $layoutOpts);

        if (!empty($layoutOpts['footer'])) {
            $page['regions']['footer'] = PageBuilderFooterNormalizer::normalizeFooterBlocks(
                $page['regions']['footer'],
                $this->footerNormalizeOpts($page, $layoutOpts),
            );
        }

        $regions         = $page['regions'];
        $hasSiteHeader   = !empty($layoutOpts['site_header']);
        $hasHero         = !empty($layoutOpts['hero']);
        $hasChannel      = !empty($layoutOpts['channel']);
        $hasFooter       = !empty($layoutOpts['footer']);
        $chromeFallbacks = !isset($layoutOpts['chrome_fallbacks']) || !empty($layoutOpts['chrome_fallbacks']);
        $chrome          = $this->resolveChromeBlocks($page);

        $layoutName = isset($page['layout']) ? (string) $page['layout'] : 'base';
        if (!preg_match('/^[a-z0-9_-]+$/i', $layoutName)) {
            $layoutName = 'base';
        }

        $layoutMod = isset($page['layout_mod']) ? (string) $page['layout_mod'] : '';
        if ($layoutMod !== '' && !preg_match('/^[a-z0-9_-]+$/i', $layoutMod)) {
            $layoutMod = '';
        }
        if ($layoutMod === '') {
            $layoutMod = $route === 'index/index' ? 'home' : 'list';
            $meta      = PageRegistry::get($route);
            if ($meta !== null && (string) $meta['page_type'] !== '') {
                $layoutMod = (string) $meta['page_type'];
            }
        }

        $allBlocks = $this->collectAllBlocksFromPage($page);
        if ($chromeFallbacks) {
            foreach ($chrome as $chromeBlock) {
                $allBlocks[] = $chromeBlock;
            }
        }
        $pageType = isset($page['page_type']) ? strtolower((string) $page['page_type']) : '';
        // layoutOpts.pb_asset_bundle：发布编译写合并包引用；预览/单测默认仍多文件（见 PageBuilderPageAssetBundler）
        $headAssets  = $this->emitHeadAssets($allBlocks, $route, !empty($layoutOpts['pb_asset_bundle']));
        $needsBanner = $this->needsBannerScript($regions['content']);
        $memberHead  = '';
        if (!PageRegistry::isAuthPageRoute($route)
            && ($layoutMod === 'member' || $pageType === 'member')) {
            $memberHead = $this->emitSharedMemberAssetTags($route);
        }

        $extends = $this->packName . '/html/layout/' . $layoutName . '.twig';
        $out     = self::GENERATED_HEADER . "\n";
        $out .= "{% extends '" . $extends . "' %}\n";
        $out .= "{% block layout_mod %} " . $layoutMod . "{% endblock %}\n";
        $out .= '{% block page_class %} ' . $this->resolvePageClass($route, $layoutMod, $pageType, $page) . '{% endblock %}' . "\n";
        $out .= "{% block title %}{% if maccms.site_title %}{{ maccms.site_title }}{% else %}{{ maccms.site_name }}{% endif %}{% endblock %}\n\n";
        $out .= "{% block head %}\n";
        $out .= $memberHead;
        $out .= $headAssets;
        if ($needsBanner) {
            $out .= $this->bannerScriptContent();
        }
        $out .= "{% endblock %}\n\n";

        $pathOffset = 0;
        if ($hasSiteHeader) {
            $sh = $regions['site_header'];
            $out .= "{% block site_header %}\n";
            if ($sh !== []) {
                $out .= $this->compileRegionBlocks($sh, 1, 'sh', $pathOffset);
            } elseif ($chromeFallbacks) {
                $out .= $this->compileChromeInclude($chrome, 'site_nav', 1, 'sh/0');
            }
            $out .= "{% endblock %}\n\n";
            $pathOffset += 10;
        }

        if ($hasHero) {
            $hero = $regions['hero'];
            $out .= "{% block hero %}\n";
            if ($hero !== []) {
                $out .= $this->compileRegionBlocks($hero, 1, 'hero', $pathOffset);
            } elseif ($chromeFallbacks && $this->shouldCompileChromeFallback($page, 'header_decor')) {
                $out .= $this->compileChromeInclude($chrome, 'header_decor', 1, 'hero/0');
            }
            $out .= "{% endblock %}\n\n";
            $pathOffset += 10;
        }

        if ($hasChannel) {
            $channelBlocks = $regions['channel'];
            $out .= "{% block channel %}\n";
            if ($channelBlocks !== []) {
                $out .= $this->compileRegionBlocks($channelBlocks, 1, 'ch', $pathOffset);
            } elseif ($chromeFallbacks && $this->shouldCompileChromeFallback($page, 'channel_strip')) {
                $out .= $this->compileChromeInclude($chrome, 'channel_strip', 1, 'ch/0');
            }
            $out .= "{% endblock %}\n\n";
            $pathOffset += 10;
        }

        $contentBlocks               = $regions['content'];
        [$aboveWrap, $contentBlocks] = $this->splitSearchBarAd($contentBlocks);
        if ($aboveWrap !== []) {
            $out .= "{% block above_wrap %}\n";
            $out .= $this->compileRegionBlocks($aboveWrap, 0, 'aw', 0);
            $out .= "{% endblock %}\n\n";
        }
        $out .= "{% block content %}\n";
        $out .= $this->compileRegionBlocks($contentBlocks, 0, '', 0);
        $out .= "{% endblock %}\n\n";

        $sidebarBlocks = $regions['sidebar'];
        $out .= "{% block sidebar %}\n";
        $out .= $this->compileRegionBlocks($sidebarBlocks, 1, 'sb', $pathOffset + 100);
        $out .= "{% endblock %}\n\n";

        if ($hasFooter) {
            $footerBlocks = $regions['footer'];
            $out .= "{% block footer %}\n";
            if ($footerBlocks !== []) {
                $out .= $this->compileRegionBlocks($footerBlocks, 1, 'ft', $pathOffset + 200);
            }
            $out .= "{% endblock %}\n\n";
        }

        return $out;
    }

    /**
     * 历史：搜索页 search_v 曾编译到 `above_wrap`；现由 {@see PageBuilderHomepageSanitizer::relocateSearchVAd()} 进 channel（横幅1 上）。
     *
     * @param list<mixed> $blocks
     *
     * @return array{0: list<array<string, mixed>>, 1: list<mixed>}
     */
    private function splitSearchBarAd(array $blocks): array
    {
        return [[], $blocks];
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     *
     * @return array<string, mixed>
     */
    private function footerNormalizeOpts(array $page, array $layoutOpts): array
    {
        $opts = [];
        if (isset($page['footer_copyright']) && is_scalar($page['footer_copyright'])) {
            $opts['copyright'] = (string) $page['footer_copyright'];
        }
        $scaffold = isset($page['scaffold']) && is_array($page['scaffold']) ? $page['scaffold'] : [];
        if (!empty($scaffold['hide_pb_bottom_nav']) || !empty($layoutOpts['hide_pb_bottom_nav'])) {
            $opts['hide_bottom_nav'] = true;
        }

        return $opts;
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     *
     * @return array<string, mixed>
     */
    private function resolveLayoutOpts(array $page, array $layoutOpts): array
    {
        if ($layoutOpts !== []) {
            return array_merge([
                'site_header'      => false,
                'hero'             => false,
                'channel'          => false,
                'footer'           => false,
                'chrome_fallbacks' => false,
            ], $layoutOpts);
        }

        $pageType = isset($page['page_type']) ? strtolower((string) $page['page_type']) : 'home';

        return [
            'site_header'      => true,
            'hero'             => true,
            'channel'          => true,
            'footer'           => true,
            'chrome_fallbacks' => $pageType === 'home',
            'page_type'        => $pageType,
        ];
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<array<string, mixed>>
     */
    private function resolveChromeBlocks(array $page): array
    {
        $saved  = [];
        $chrome = isset($page['chrome']) && is_array($page['chrome']) ? $page['chrome'] : [];
        foreach ($chrome as $block) {
            if (!is_array($block) || empty($block['component'])) {
                continue;
            }
            $saved[(string) $block['component']] = $block;
        }

        $defaults = [
            ['component' => 'site_nav', 'props' => ['max' => 8, 'show_search' => true, 'type_ids' => []]],
            ['component' => 'header_decor', 'props' => ['width' => '100%', 'height' => 72, 'image' => '']],
            [
                'component' => 'channel_strip',
                'props'     => [
                    'compact'    => false,
                    'chip_limit' => 11,
                    'show_icons' => true,
                    'show_more'  => true,
                    'show_live'  => false,
                    'show_gbook' => true,
                    'show_map'   => true,
                    'type_ids'   => [],
                ],
            ],
            ['component' => 'site_footer', 'props' => []],
        ];

        $out = [];
        foreach ($defaults as $def) {
            $id = (string) $def['component'];
            if (isset($saved[$id])) {
                $merged   = $saved[$id];
                $props    = isset($merged['props']) && is_array($merged['props']) ? $merged['props'] : [];
                $defProps = $def['props'];
                foreach ($defProps as $k => $v) {
                    if (!array_key_exists($k, $props) || $props[$k] === '' || $props[$k] === null) {
                        $props[$k] = $v;
                    }
                }
                $merged['props']     = $props;
                $merged['component'] = $id;
                $out[]               = $merged;
                continue;
            }
            $out[] = $def;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $page
     */
    private function shouldCompileChromeFallback(array $page, string $component): bool
    {
        $opts = isset($page['chrome_opts']) && is_array($page['chrome_opts']) ? $page['chrome_opts'] : [];
        if (array_key_exists($component, $opts)) {
            return !empty($opts[$component]);
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $chrome
     */
    private function compileChromeInclude(array $chrome, string $componentId, int $depth, string $markerPath): string
    {
        foreach ($chrome as $idx => $block) {
            if (empty($block['component'])) {
                continue;
            }
            if ((string) $block['component'] !== $componentId) {
                continue;
            }
            $props = isset($block['props']) && is_array($block['props']) ? $block['props'] : [];
            $inner = $this->compileLeafInclude($componentId, $props, $depth);
            if ($this->previewMarkers && $markerPath !== '') {
                return $this->wrapPreviewHost($inner, $componentId, $markerPath, $depth);
            }

            return $inner;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function normalizePageDefinition(array $page): array
    {
        $regions = [
            'site_header' => [],
            'hero'        => [],
            'channel'     => [],
            'content'     => [],
            'sidebar'     => [],
            'footer'      => [],
        ];
        if (isset($page['regions']) && is_array($page['regions'])) {
            foreach (array_keys($regions) as $key) {
                if (isset($page['regions'][$key]) && is_array($page['regions'][$key])) {
                    $regions[$key] = $page['regions'][$key];
                }
            }
        }
        if ($regions['content'] === [] && isset($page['blocks']) && is_array($page['blocks'])) {
            $regions['content'] = $page['blocks'];
        }
        $page['regions'] = $regions;

        return $page;
    }

    /**
     * @param array<mixed> $blocks
     */
    private function compileRegionBlocks(array $blocks, int $depth, string $pathPrefix, int $pathOffset): string
    {
        if ($blocks === []) {
            return '';
        }

        return $this->compileBlocks($blocks, $depth, $pathPrefix, $pathOffset);
    }

    /**
     * @param array<mixed> $blocks
     */
    private function compileBlocks(array $blocks, int $depth, string $pathPrefix, int $pathOffset = 0): string
    {
        $out = '';
        foreach ($blocks as $i => $block) {
            if (!is_array($block) || !$this->isBlockEnabled($block)) {
                continue;
            }
            if ($pathPrefix === '') {
                $path = (string) ($pathOffset + $i);
            } else {
                $path = $pathPrefix . '/' . $i;
            }
            if (isset($block['type']) && (string) $block['type'] === 'include') {
                $out .= $this->compilePathInclude($block, $depth, $path);
                continue;
            }
            if (empty($block['component'])) {
                continue;
            }
            $out .= $this->compileBlock($block, $depth, $path);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $block
     */
    private function compileBlock(array $block, int $depth, string $path): string
    {
        $comp  = (string) $block['component'];
        $props = isset($block['props']) && is_array($block['props']) ? $block['props'] : [];
        $slots = isset($block['slots']) && is_array($block['slots']) ? $block['slots'] : [];

        if ($comp === 'section') {
            $inner = $this->compileSection($props, $slots, $depth, $path);
        } elseif ($comp === 'filmstrip_layout') {
            $inner = $this->compileFilmstripLayout($props, $slots, $depth, $path);
        } elseif ($comp === 'columns') {
            $inner = $this->compileColumns($props, $slots, $depth, $path);
        } elseif ($comp === 'grid') {
            $inner = $this->compileGrid($props, $slots, $depth, $path);
        } elseif ($comp === 'content_feed') {
            $inner = $this->compileLeafInclude('content_feed', $props, $depth);
        } elseif ($comp === 'rank_feed') {
            $style     = isset($props['style']) ? (string) $props['style'] : 'panel';
            $innerComp = $style === 'inline' ? 'rank_inline' : 'rank_list';
            $inner     = $this->compileLeafInclude($innerComp, $props, $depth);
        } elseif ($slots !== []) {
            $inner = $this->compileSlottedInclude($comp, $props, $slots, $depth, $path);
        } else {
            $inner = $this->compileLeafInclude($comp, $props, $depth);
        }

        if ($this->previewMarkers && $path !== '') {
            return $this->wrapPreviewHost($inner, $comp, $path, $depth);
        }

        return $inner;
    }

    /**
     * @param array<string, mixed> $props
     * @param array<string, mixed> $slots
     */
    private function compileSection(array $props, array $slots, int $depth, string $path): string
    {
        $pad      = str_repeat('  ', $depth);
        $variant  = isset($props['variant']) ? (string) $props['variant'] : 'plain';
        $title    = isset($props['title']) ? (string) $props['title'] : '';
        $titleKey = '';
        if (isset($props['title_lang_key'])) {
            $titleKey = (string) $props['title_lang_key'];
        } elseif (isset($props['title_key'])) {
            $titleKey = (string) $props['title_key'];
        }
        $more         = isset($props['more_url']) ? (string) $props['more_url'] : '';
        $icon         = isset($props['icon']) ? (string) $props['icon'] : '';
        $headSort     = isset($props['head_sort']) ? (string) $props['head_sort'] : '';
        $sortRoute    = isset($props['sort_route']) ? (string) $props['sort_route'] : 'show';
        $secSlug      = $title !== '' ? $title : ($titleKey !== '' ? $titleKey : 'sec');
        $secId        = 'pb-' . strtolower((string) preg_replace('/[^a-z0-9]+/', '-', $secSlug));
        $ico          = $this->sectionIcon($icon);
        $cardClass    = $variant === 'card' ? ' bili-sec--card' : '';
        $body         = isset($slots['body']) && is_array($slots['body']) ? $slots['body'] : [];
        $body         = $this->markNestedSelfTitleHidden(array_values($body));
        $usesHeadSort = in_array($headSort, ['vod_show', 'vod_index', 'content_show'], true);

        $secHead = $this->componentTplPath('_shared/sec_head.twig');
        $out     = $pad . "<section class=\"bili-sec{$cardClass}\" aria-labelledby=\"{$secId}\">\n";
        if ($usesHeadSort) {
            $out .= $pad . "  {% set sort_links = [] %}\n";
            $out .= $pad . '  {% set head_sort = ' . $this->twigString($headSort) . " %}\n";
            $out .= $pad . '  {% set sort_route = ' . $this->twigString($sortRoute) . " %}\n";
            foreach ($this->sectionSortLinksTwigLines() as $line) {
                $out .= $pad . '  ' . $line . "\n";
            }
        }
        $moreExpr = $usesHeadSort ? "''" : $this->compileSectionMoreUrlExpr($body, $more);
        $out .= $pad . "  {% include '" . $secHead . "' with {\n";
        $out .= $pad . "    id: '{$secId}',\n";
        $out .= $pad . '    title: ' . $this->twigString($title) . ",\n";
        $out .= $pad . '    lang: ' . ($titleKey !== '' ? $this->twigString($titleKey) : "''") . ",\n";
        $out .= $pad . '    more_url: ' . $moreExpr . ",\n";
        $out .= $pad . '    sort_links: sort_links|default([]),' . "\n";
        $out .= $pad . '    icon_mod: ' . $this->twigString($ico['mod']) . ",\n";
        $out .= $pad . '    icon_name: ' . $this->twigString($ico['name']) . ",\n";
        $out .= $pad . '    show_icon: ' . ($icon !== '' ? 'true' : 'false') . "\n";
        $out .= $pad . "  } %}\n";
        $out .= $pad . "  <div class=\"bili-sec__body\">\n";
        $out .= $this->compileBlocks($body, $depth + 2, $path . '/body');
        $out .= $pad . "  </div>\n";
        $out .= $pad . "</section>\n";

        return $out;
    }

    /** 环绕子块「未选分类」时 props.type 的占位值，编译后换成运行时变量 `_pb_surround_type`。 */
    /** 编译产物的首行；前台据此识别「这份模板是 PB 编译出来的」 */
    public const GENERATED_HEADER = '{# Generated by maccmsAI Page Builder — do not edit manually #}';

    private const SURROUND_TYPE_SENTINEL = '__pb_surround_type__';

    /**
     * 环绕布局：轮播与列表锚定同一个分类，避免混分类时封面比例一高一低。
     * 布局 props.type 为单分类；子块 type 为 0/缺省时继承它；布局也没选（预设出厂为 0，各站分类 ID 不同）时，
     * 渲染期取首个顶级视频分类。
     *
     * @param array<string, mixed> $props
     * @param array<string, mixed> $slots
     */
    private function compileFilmstripLayout(array $props, array $slots, int $depth, string $path): string
    {
        $pad        = str_repeat('  ', $depth);
        $banner     = $this->inheritSurroundType(isset($slots['banner']) && is_array($slots['banner']) ? $slots['banner'] : []);
        $feed       = $this->inheritSurroundType(isset($slots['feed']) && is_array($slots['feed']) ? $slots['feed'] : []);
        $layoutType = max(0, (int) ($props['type'] ?? 0));
        $out        = $pad . '{% set _pb_surround_type = ' . $layoutType . " %}\n";
        $out .= $pad . "{% if not _pb_surround_type %}{% set _pb_surround_type = (mac_type({mid: 1, parent: 0, num: 1, order: 'asc', by: 'sort'}).list|default([])|first).type_id|default(0) %}{% endif %}\n";
        $out .= $pad . "<section class=\"bili-feed pb-cf\" aria-label=\"推荐\" data-pb-surround-layout{% if _pb_surround_type %} data-pb-surround-type=\"{{ _pb_surround_type }}\"{% endif %}>\n";
        if ($this->previewMarkers) {
            $out .= $pad . "  <div class=\"pb-surround-slot pb-surround-slot--banner\" data-pb-surround-slot=\"banner\">\n";
            $out .= $this->compileBlocks($banner, $depth + 2, $path . '/banner');
            $out .= $pad . "  </div>\n";
            $out .= $pad . "  <div class=\"pb-surround-slot pb-surround-slot--feed\" data-pb-surround-slot=\"feed\">\n";
            $out .= $this->compileBlocks($feed, $depth + 2, $path . '/feed');
            $out .= $pad . "  </div>\n";
        } else {
            $out .= $this->compileBlocks($banner, $depth + 1, $path . '/banner');
            $out .= $this->compileBlocks($feed, $depth + 1, $path . '/feed');
        }
        $out .= $pad . "</section>\n";

        return str_replace('type: ' . $this->twigString(self::SURROUND_TYPE_SENTINEL), 'type: _pb_surround_type', $out);
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return array<mixed>
     */
    private function inheritSurroundType(array $blocks): array
    {
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $props = isset($block['props']) && is_array($block['props']) ? $block['props'] : [];
            if ((int) ($props['type'] ?? 0) <= 0) {
                $props['type']       = self::SURROUND_TYPE_SENTINEL;
                $blocks[$i]['props'] = $props;
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, mixed> $props
     * @param array<mixed> $slots
     */
    private function compileColumns(array $props, array $slots, int $depth, string $path): string
    {
        $pad = str_repeat('  ', $depth);
        // 编辑器只暴露 col_left / col_right（columns/component.json）；props.cols 仅作兼容。都没有时回退 8:4。
        if (isset($props['cols']) && is_array($props['cols']) && count($props['cols']) >= 2) {
            $cols = $props['cols'];
        } else {
            $cols = [(int) ($props['col_left'] ?? 8), (int) ($props['col_right'] ?? 4)];
        }
        $parts = [];
        foreach ($cols as $c) {
            $parts[] = (int) $c . 'fr';
        }
        $colsCss = implode(' ', $parts);

        $out = $pad . '<div class="bili-columns" style="--pb-cols: ' . $colsCss . '; --pb-stack-at: '
            . (isset($props['stack_at']) ? (int) $props['stack_at'] : 720) . "px;\">\n";
        $colCount = count($cols);
        for ($i = 0; $i < $colCount; ++$i) {
            $key      = (string) $i;
            $children = isset($slots[$key]) && is_array($slots[$key]) ? $slots[$key] : [];
            $inner    = $this->compileBlocks($children, $depth + 2, $path . '/' . $i);
            if ($this->previewMarkers) {
                $out .= $pad . "  <div class=\"bili-columns__col\">\n";
                $out .= $inner;
                $out .= $pad . "  </div>\n";
            } else {
                $var = '_pb_col_' . $depth . '_' . $i;
                $out .= $pad . "  {% set {$var} %}\n";
                $out .= $inner;
                $out .= $pad . "  {% endset %}\n";
                $out .= $pad . "  {% if {$var}|trim is not empty %}<div class=\"bili-columns__col\">{{ {$var}|raw }}</div>{% endif %}\n";
            }
        }
        $out .= $pad . "</div>\n";

        return $out;
    }

    /**
     * @param array<string, mixed> $props
     * @param array<string, mixed> $slots
     */
    private function compileGrid(array $props, array $slots, int $depth, string $path): string
    {
        $pad  = str_repeat('  ', $depth);
        $minW = isset($props['min']) ? (string) $props['min'] : '280px';
        $minW = preg_replace('/[^0-9a-z%.\-]/i', '', $minW) ?? '';
        if ($minW === '') {
            $minW = '280px';
        }
        $children = isset($slots['children']) && is_array($slots['children']) ? $slots['children'] : [];
        $out      = $pad . '<div class="pb-grid--auto" style="--pb-grid-min: ' . $minW . ";\">\n";
        $out .= $this->compileBlocks($children, $depth + 1, $path . '/children');
        $out .= $pad . "</div>\n";

        return $out;
    }

    /**
     * @param array<string, mixed> $props
     */
    private function compileLeafInclude(string $comp, array $props, int $depth): string
    {
        if (!$this->isValidComponentName($comp)) {
            return '';
        }
        $pad       = str_repeat('  ', $depth);
        $path      = $this->componentTplPath($comp . '/template.twig');
        $propsTwig = $this->twigHash($props);

        return $pad . "{% include '" . $path . "' with {props: {$propsTwig}} %}\n";
    }

    /**
     * @param array<string, mixed> $props
     * @param array<string, mixed> $slots
     */
    private function compileSlottedInclude(string $comp, array $props, array $slots, int $depth, string $path): string
    {
        if (!$this->isValidComponentName($comp)) {
            return '';
        }
        $pad       = str_repeat('  ', $depth);
        $tpl       = $this->componentTplPath($comp . '/template.twig');
        $propsTwig = $this->twigHash($props);
        $body      = isset($slots['body']) && is_array($slots['body']) ? $slots['body'] : [];
        $bodyTwig  = $this->compileBlocks($body, $depth + 1, $path !== '' ? ($path . '/body') : 'body');

        $out = $pad . "{% set _pb_slot_body %}\n";
        $out .= $bodyTwig;
        $out .= $pad . "{% endset %}\n";
        $out .= $pad . "{% include '{$tpl}' with {props: {$propsTwig}, member_body: _pb_slot_body} %}\n";

        return $out;
    }

    /**
     * @param array<string, mixed> $block
     */
    private function compilePathInclude(array $block, int $depth, string $path): string
    {
        $rel = str_replace('\\', '/', (string) ($block['path'] ?? ''));
        $rel = ltrim($rel, '/');
        if ($rel === '' || str_contains($rel, '..')) {
            return '';
        }
        if (!str_starts_with($rel, 'page-builder-components/') && !str_starts_with($rel, 'html/')) {
            return '';
        }
        $pad   = str_repeat('  ', $depth);
        $esc   = str_replace("'", "\\'", $rel);
        $inner = $pad . "{% include '" . $this->packName . '/' . $esc . "' %}\n";
        if ($this->previewMarkers && $path !== '') {
            return $this->wrapPreviewHost($inner, 'include', $path, $depth);
        }

        return $inner;
    }

    /**
     * @param array<mixed> $body
     */
    private function compileSectionMoreUrlExpr(array $body, string $fallbackMore): string
    {
        if ($body !== [] && is_array($body[0]) && isset($body[0]['component'])) {
            $child   = $body[0];
            $comp    = (string) $child['component'];
            $p       = isset($child['props']) && is_array($child['props']) ? $child['props'] : [];
            $typeRaw = $p['type'] ?? 0;
            $typeId  = $typeRaw === 'current' ? 0 : (int) $typeRaw;
            $by      = isset($p['by']) ? (string) $p['by'] : 'time';
            $order   = isset($p['order']) ? (string) $p['order'] : 'desc';
            if ($comp === 'rank_list' || $comp === 'rank_feed' || $comp === 'rank_inline') {
                return "mac_url('label/rank')";
            }
            if ($comp === 'topic_list') {
                return "mac_url('topic/index')";
            }
            if ($comp === 'vod_list') {
                return $this->compileVodMoreUrlExpr($typeId, $by, $order);
            }
            // ：与 macros.twig `pb_section_more_url` / section template 对齐——
            // 不把「更多」编成 mac_url('art/show')（ModuleShow 缺发布页时 404）。
            if ($comp === 'art_list') {
                return $this->compileArtMoreUrlExpr($typeId, $by);
            }
            if ($comp === 'manga_list') {
                return $this->compileMangaMoreUrlExpr($typeId);
            }
        }
        if ($fallbackMore !== '') {
            if (in_array($fallbackMore, ['art/show', 'art/type'], true)) {
                return $this->compileArtMoreUrlExpr(0, 'time');
            }
            if ($fallbackMore === 'manga/show') {
                return $this->compileMangaMoreUrlExpr(0);
            }

            return 'mac_url(' . $this->twigString($fallbackMore) . ')';
        }

        return "''";
    }

    /**
     * 对齐 `pb_section_more_url` 的 art_list 分支与 section 对 art/show|art/type 的改写。
     */
    private function compileArtMoreUrlExpr(int $typeId, string $by): string
    {
        $byExpr = $this->twigString($by);
        if ($typeId > 0) {
            return "mac_url_type({type_id: {$typeId}, type_mid: 2}, {by: {$byExpr}}, 'show')";
        }

        // 表达式内两次调用 mac_top_types，避免在 more_url: 槽位写 {% set %}。
        return '(mac_top_types(2, 1)|first ? mac_url_type(mac_top_types(2, 1)|first, {by: '
            . $byExpr . "}, 'show') : mac_url('art/search'))";
    }

    /**
     * 对齐 `pb_section_more_url` 的 manga_list 分支。
     */
    private function compileMangaMoreUrlExpr(int $typeId): string
    {
        if ($typeId > 0) {
            return "mac_url_type({type_id: {$typeId}, type_mid: 12})";
        }

        return "mac_url('manga/index')";
    }

    private function compileVodMoreUrlExpr(int $typeId, string $by, string $order): string
    {
        if ($typeId > 0) {
            return "mac_url_type({type_id: {$typeId}, type_mid: 1}, {by: " . $this->twigString($by) . ', order: ' . $this->twigString($order) . "}, 'show')";
        }
        if ($by === 'hits_month') {
            return "mac_url('label/rank') ~ '#month'";
        }
        if ($by === 'hits_week') {
            return "mac_url('label/rank') ~ '#week'";
        }
        if ($by === 'hits_day') {
            return "mac_url('label/rank') ~ '#day'";
        }

        return "mac_url('vod/index', {by: " . $this->twigString($by) . ', order: ' . $this->twigString($order) . '})';
    }

    /**
     * body.page_class（对齐 v10 `TwigPageCompiler` 的 pb-components-only + 会员子页修饰符）。
     */
    /**
     * @param array<string, mixed> $page
     */
    private function resolvePageClass(string $route, string $layoutMod, string $pageType, array $page = []): string
    {
        $route  = PageRegistry::normalizeRoute($route);
        $isAuth = PageRegistry::isAuthPageRoute($route);
        $class  = 'pb-components-only';

        if ($isAuth) {
            $class .= ' page-auth';
        } elseif ($layoutMod === 'home' || $route === 'index/index') {
            $class .= ' page-home';
        }
        if (!$isAuth && $layoutMod === 'novel-home') {
            $class .= ' page-novel-home';
        }
        if (!$isAuth && $layoutMod === 'manga-home') {
            $class .= ' page-manga-home';
        }
        if (!$isAuth && $layoutMod === 'detail') {
            if ($route === 'vod/detail') {
                $class .= ' page-vod-detail';
            } elseif ($route === 'manga/detail') {
                $class .= ' page-manga-detail';
            } elseif ($route === 'art/detail') {
                $class .= ' page-art-detail';
            }
        }

        if (!$isAuth && ($layoutMod === 'member' || $pageType === 'member')) {
            $class .= ' page-member';
            $class .= $this->memberPageModifierClass($route);
        } elseif (!$isAuth && $layoutMod !== '' && !in_array($layoutMod, ['novel-home', 'manga-home', 'detail'], true)) {
            $safe = preg_replace('/[^a-z0-9_-]/i', '', $layoutMod);
            if (is_string($safe) && $safe !== '') {
                $class .= ' page-' . $safe;
            }
        }

        if (PageRegistry::isImmersiveRoute($route)) {
            if ($route === 'art/read') {
                $class .= ' page-novel-read';
            } elseif ($route === 'manga/play') {
                $class .= ' page-manga-play';
            }
        }

        $extraPageClass = isset($page['extra_page_class']) ? trim((string) $page['extra_page_class']) : '';
        if ($extraPageClass !== '' && preg_match('/^[a-z0-9_ -]+$/i', $extraPageClass)) {
            $class = trim($class . ' ' . $extraPageClass);
        }

        return $class;
    }

    /**
     * 会员子页 body 修饰 class（对齐 v10 `TwigPageCompiler::memberPageModifierClass`）。
     */
    private function memberPageModifierClass(string $route): string
    {
        $route = PageRegistry::normalizeRoute($route);
        $map   = [
            'user/upgrade'     => ' page-member--upgrade body-buy-upgrade-combo',
            'user/buy'         => ' page-member--upgrade body-buy-upgrade-combo',
            'user/orders'      => ' page-member--orders',
            'user/pay'         => ' page-member--pay',
            'user/cards'       => ' page-member--cards',
            'user/dynamics'    => ' page-member--dynamics page-user-social',
            'user/notify'      => ' page-member--notify',
            'user/benefits'    => ' page-member--benefits',
            'user/favs'        => ' page-member--favs',
            'user/plays'       => ' page-member--plays',
            'user/checkin'     => ' page-member--checkin mac-checkin-wrap user-checkin-page',
            'user/invite'      => ' page-member--invite',
            'user/plog'        => ' page-member--plog',
            'user/mall'        => ' page-member--mall user-mall-page',
            'user/mall_orders' => ' page-member--mall user-mall-page',
            'user/bind'        => ' page-member--bind user-bind-page-wrap',
            'user/unbind'      => ' page-member--unbind',
            'user/cash'        => ' page-member--cash',
            'user/info'        => ' page-member--info',
            'user/index'       => ' page-member--index',
        ];

        return $map[$route] ?? '';
    }

    /**
     * 会员页共享样式（对齐 v10 `TwigPageCompiler::emitSharedMemberAssetTags`）。
     */
    private function emitSharedMemberAssetTags(string $route): string
    {
        $route = PageRegistry::normalizeRoute($route);
        $rel   = PageBuilderKitPaths::themeComponentsRel();
        $base  = $rel . '/_shared/css/';
        $out   = "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "member.css') }}\">\n";
        $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "member-mobile.css') }}\">\n";
        if ($route === 'user/favs' || $route === 'user/plays') {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "member-favs.css') }}\">\n";
        }
        if (in_array($route, ['user/upgrade', 'user/buy', 'user/orders', 'user/cards', 'user/pay'], true)) {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "pay.css') }}\">\n";
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "coupon.css') }}\">\n";
        }
        if ($route === 'user/pay') {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "dialogs.css') }}\">\n";
        }
        if (in_array($route, ['user/orders', 'user/cards', 'user/plog', 'user/invite', 'user/cash'], true)) {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "records.css') }}\">\n";
        }
        if ($route === 'user/upgrade' || $route === 'user/buy') {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "upgrade.css') }}\">\n";
        }
        if ($route === 'user/notify') {
            $out .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $base . "notify.css') }}\">\n";
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $allBlocks
     */
    private function emitHeadAssets(array $allBlocks, string $route, bool $assetBundle): string
    {
        $comps = $this->resolveHeadComponentIds($allBlocks);
        if ($assetBundle) {
            return PageBuilderPageAssetBundler::emitBundleHeadTags($route);
        }

        $catalog  = new PageBuilderKitCatalog();
        $dirs     = $catalog->discoverComponentDirs();
        $rel      = PageBuilderKitPaths::themeComponentsRel();
        $lines    = '';
        $peersCss = PageBuilderKitPaths::kitRoot() . '/shared/css/peers.css';
        if (is_file($peersCss)) {
            $lines .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $rel . "/_shared/css/peers.css') }}\">\n";
        }
        foreach ($catalog->peerStyleAssetsForComponents($comps) as $sharedAsset) {
            $abs = PageBuilderKitPaths::kitRoot() . '/shared/' . $sharedAsset;
            if (!is_file($abs) || filesize($abs) === 0) {
                continue;
            }
            if (str_ends_with($sharedAsset, '.css')) {
                $lines .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $rel . '/_shared/' . $sharedAsset . "') }}\">\n";
            } elseif (str_ends_with($sharedAsset, '.js')) {
                $lines .= "<script src=\"{{ asset('" . $rel . '/_shared/' . $sharedAsset . "') }}\" defer></script>\n";
            }
        }
        foreach ($comps as $comp) {
            $dir = $dirs[$comp] ?? '';
            if ($dir !== '' && is_file($dir . '/style.css') && filesize($dir . '/style.css') > 0) {
                $lines .= "<link rel=\"stylesheet\" href=\"{{ asset('" . $rel . '/' . $comp . "/style.css') }}\">\n";
            }
            if ($dir !== '' && is_file($dir . '/script.js') && filesize($dir . '/script.js') > 0) {
                $lines .= "<script src=\"{{ asset('" . $rel . '/' . $comp . "/script.js') }}\" defer></script>\n";
            }
        }

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $allBlocks
     *
     * @return list<string>
     */
    public function resolveHeadComponentIds(array $allBlocks): array
    {
        $comps = [];
        $this->walkComponents($allBlocks, $comps);
        $catalog = new PageBuilderKitCatalog();
        $peers   = new PageBuilderComponentPeers();
        foreach ($peers->expandIds(array_keys($comps), $catalog->discoverComponentDirs()) as $comp) {
            $comps[$comp] = true;
        }
        $ids = array_keys($comps);
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * 与 compilePageTwig 用于 head 的区块集合一致（regions + chrome fallback），供发布合并包。
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $layoutOpts
     *
     * @return list<array<string, mixed>>
     */
    public function collectBlocksForAssetBundle(array $page, array $layoutOpts = []): array
    {
        $page       = $this->normalizePageDefinition($page);
        $layoutOpts = $this->resolveLayoutOpts($page, $layoutOpts);
        if (!empty($layoutOpts['footer'])) {
            $page['regions']['footer'] = PageBuilderFooterNormalizer::normalizeFooterBlocks(
                $page['regions']['footer'],
                $this->footerNormalizeOpts($page, $layoutOpts),
            );
        }
        $chromeFallbacks = !isset($layoutOpts['chrome_fallbacks']) || !empty($layoutOpts['chrome_fallbacks']);
        $allBlocks       = $this->collectAllBlocksFromPage($page);
        if ($chromeFallbacks) {
            foreach ($this->resolveChromeBlocks($page) as $chromeBlock) {
                $allBlocks[] = $chromeBlock;
            }
        }

        return $allBlocks;
    }

    /**
     * @param array<mixed> $blocks
     * @param array<string, true> $comps
     */
    private function walkComponents(array $blocks, array &$comps): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block) || !$this->isBlockEnabled($block)) {
                continue;
            }
            $c = (string) ($block['component'] ?? '');
            if ($c !== '' && $this->isValidComponentName($c)) {
                $comps[$c] = true;
            }
            if (isset($block['slots']) && is_array($block['slots'])) {
                foreach ($block['slots'] as $children) {
                    if (is_array($children)) {
                        $this->walkComponents($children, $comps);
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<array<string, mixed>>
     */
    private function collectAllBlocksFromPage(array $page): array
    {
        $all = [];
        foreach ($page['regions'] as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $b) {
                if (is_array($b)) {
                    $all[] = $b;
                }
            }
        }

        return $all;
    }

    /**
     * @param array<mixed> $blocks
     */
    private function needsBannerScript(array $blocks): bool
    {
        foreach ($blocks as $b) {
            if (!is_array($b) || empty($b['component'])) {
                continue;
            }
            $c = (string) $b['component'];
            if ($c === 'vod_carousel' || $c === 'carousel-filmstrip' || $c === 'carousel-fullbleed') {
                return true;
            }
            if (isset($b['slots']) && is_array($b['slots'])) {
                foreach ($b['slots'] as $children) {
                    if (is_array($children) && $this->needsBannerScript($children)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function bannerScriptContent(): string
    {
        return "<script>\n"
            . "(function () {\n"
            . "  function initBanner(root) {\n"
            . "    if (!root) return;\n"
            . "    var slides = root.querySelectorAll('.bili-feed__slide, .pb-cf__slide');\n"
            . "    var dots = root.querySelectorAll('.bili-feed__dot, .pb-cf__dot');\n"
            . "    if (!slides.length) return;\n"
            . "    var i = 0, timer = null, n = slides.length;\n"
            . "    function go(to) { i = (to + n) % n; slides.forEach(function (el, k) { el.classList.toggle('is-on', k === i); }); dots.forEach(function (el, k) { el.classList.toggle('is-on', k === i); }); }\n"
            . "    function next(d) { go(i + (d || 1)); }\n"
            . "    function arm() { clearInterval(timer); if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return; timer = setInterval(function () { next(1); }, 4500); }\n"
            . "    dots.forEach(function (d) { d.addEventListener('click', function () { go(parseInt(d.getAttribute('data-i'), 10) || 0); arm(); }); });\n"
            . "    go(0); arm();\n"
            . "  }\n"
            . "  document.querySelectorAll('[data-pb-surround-layout]').forEach(initBanner);\n"
            . "})();\n</script>\n";
    }

    private function wrapPreviewHost(string $inner, string $comp, string $path, int $depth): string
    {
        $pad     = str_repeat('  ', $depth);
        $escPath = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
        $escComp = htmlspecialchars($comp, ENT_QUOTES, 'UTF-8');

        return $pad . '<div class="pb-block-host" data-pb-path="' . $escPath . '" data-pb-component="' . $escComp . '">' . "\n"
            . $inner
            . $pad . "</div>\n";
    }

    /**
     * kit `shared/section_sort_links.twig` 正文（去掉首行注释与重复的 sort_links 初始化），
     * 内联进编译产物，避免 include 独立作用域导致 sort_links 传不到 sec_head。
     *
     * @return list<string>
     */
    private function sectionSortLinksTwigLines(): array
    {
        $path = PageBuilderKitPaths::kitRoot() . '/shared/section_sort_links.twig';
        if (!is_file($path)) {
            return [];
        }
        $raw = (string) file_get_contents($path);
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, '{#')) {
                continue;
            }
            if (str_contains($line, '{% set sort_links = [] %}')) {
                continue;
            }

            $out[] = rtrim($line);
        }

        return $out;
    }

    /**
     * section 已渲染 sec_head 时，压制自带标题的子块（rank_list / rank_card），避免双标题。
     *
     * @param list<mixed> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function markNestedSelfTitleHidden(array $blocks): array
    {
        $selfTitleComps = [
            'rank_list',
            'rank_card',
            'rank_feed',
            'gbook_list',
        ];
        $out = [];
        foreach ($blocks as $b) {
            if (!is_array($b)) {
                continue;
            }
            $comp = isset($b['component']) ? (string) $b['component'] : '';
            if ($comp !== '' && in_array($comp, $selfTitleComps, true)) {
                if (!isset($b['props']) || !is_array($b['props'])) {
                    $b['props'] = [];
                }
                $b['props']['hide_title'] = true;
            }
            $out[] = $b;
        }

        return $out;
    }

    /**
     * @return array{name: string, mod: string}
     */
    private function sectionIcon(string $icon): array
    {
        return match ($icon) {
            'fire'       => ['name' => 'star', 'mod' => 'hot'],
            'book'       => ['name' => 'channel-manga', 'mod' => 'art'],
            'collection' => ['name' => 'channel-topic', 'mod' => 'c2'],
            'bar-chart'  => ['name' => 'channel-rank', 'mod' => 'hot'],
            'newspaper'  => ['name' => 'channel-gbook', 'mod' => 'art'],
            'broadcast'  => ['name' => 'channel-live', 'mod' => 'hot'],
            default      => ['name' => 'film', 'mod' => 'type'],
        };
    }

    private function componentTplPath(string $relUnderComponents): string
    {
        $rel = PageBuilderKitPaths::themeComponentsRel() . '/' . ltrim($relUnderComponents, '/');

        return $this->packName . '/' . $rel;
    }

    private function isValidComponentName(string $comp): bool
    {
        return $comp !== '' && preg_match('/^[a-z0-9_-]+$/i', $comp) === 1;
    }

    /**
     * @param array<string, mixed> $block
     */
    private function isBlockEnabled(array $block): bool
    {
        return !array_key_exists('enabled', $block) || !empty($block['enabled']);
    }

    private function sanitizePackName(string $packName): string
    {
        $packName = trim($packName);
        if ($packName === '' || preg_match('/^[a-z0-9_-]+$/i', $packName) !== 1) {
            return 'default';
        }

        return $packName;
    }

    private function normalizeRoute(string $route): string
    {
        $route = trim(str_replace('\\', '/', $route), '/');
        if ($route === '' || $route === 'index') {
            return 'index/index';
        }
        if (!str_contains($route, '/')) {
            return $route . '/index';
        }

        return $route;
    }

    private function twigString(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace("'", "\\'", $value);

        return "'" . $value . "'";
    }

    /**
     * 对象数组（bottom_nav / ads_grid 的 items、filmstrip rails）→ Twig 字面量。
     * 对齐 v10 `TwigPageCompiler::twigInlineArray`；标量数组仍由 {@see twigHash()} 专项处理。
     *
     * @param array<mixed> $list
     */
    private function twigInlineArray(array $list): string
    {
        $rows = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($row as $ck => $cv) {
                if (is_int($cv) || is_float($cv)) {
                    $cells[] = $ck . ': ' . $cv;
                } elseif (is_bool($cv)) {
                    $cells[] = $ck . ': ' . ($cv ? 'true' : 'false');
                } else {
                    $cells[] = $ck . ': ' . $this->twigString((string) $cv);
                }
            }
            if ($cells !== []) {
                $rows[] = '{ ' . implode(', ', $cells) . ' }';
            }
        }

        return '[' . implode(', ', $rows) . ']';
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function twigHash(array $arr): string
    {
        if ($arr === []) {
            return '{}';
        }
        $parts = [];
        foreach ($arr as $k => $v) {
            if (is_array($v)) {
                if ($k === 'type_ids') {
                    $ids = [];
                    foreach ($v as $id) {
                        $id = (int) $id;
                        if ($id > 0) {
                            $ids[] = $id;
                        }
                    }
                    $parts[] = $k . ': [' . implode(', ', $ids) . ']';
                } elseif ($k === 'items' || $k === 'rails') {
                    // bottom_nav / ads_grid 外链与菜单项；缺此分支时编译成 props:{}，前台回落默认路由
                    $parts[] = $k . ': ' . $this->twigInlineArray($v);
                }
                continue;
            }
            if (is_bool($v)) {
                $parts[] = $k . ': ' . ($v ? 'true' : 'false');
            } elseif ($k === 'height' && is_numeric($v)) {
                $parts[] = $k . ': ' . (int) $v;
            } elseif (is_int($v) || is_float($v)) {
                $parts[] = $k . ': ' . $v;
            } else {
                $parts[] = $k . ': ' . $this->twigString((string) $v);
            }
        }

        return '{ ' . implode(', ', $parts) . ' }';
    }

    /**
     * 多条 module/show PB 路由共用 type/index.twig 时，按 type.mid 合并 content 区块。
     *
     * @param array<int, string> $fullTwigByMid mid => 完整编译 twig
     */
    public static function mergeTypeIndexTwigsByMid(array $fullTwigByMid): string
    {
        if ($fullTwigByMid === []) {
            return '';
        }
        if (count($fullTwigByMid) === 1) {
            return (string) reset($fullTwigByMid);
        }

        ksort($fullTwigByMid, SORT_NUMERIC);
        $shellMid = isset($fullTwigByMid[1]) ? 1 : (int) array_key_first($fullTwigByMid);
        $shell    = $fullTwigByMid[$shellMid];
        if ($shell === '') {
            return '';
        }

        $mids = array_keys($fullTwigByMid);
        sort($mids, SORT_NUMERIC);
        $mergedContent = '';
        foreach ($mids as $i => $mid) {
            $content = self::extractTwigBlock($fullTwigByMid[$mid], 'content') ?? '';
            if ($i === 0) {
                $mergedContent .= '{% if type.mid == ' . $mid . ' %}' . "\n" . $content . "\n";
                continue;
            }
            $mergedContent .= '{% elseif type.mid == ' . $mid . ' %}' . "\n" . $content . "\n";
        }
        $fallbackMid  = isset($fullTwigByMid[1]) ? 1 : $mids[0];
        $fallbackBody = self::extractTwigBlock($fullTwigByMid[$fallbackMid], 'content') ?? '';
        $mergedContent .= '{% else %}' . "\n" . $fallbackBody . "\n{% endif %}\n";

        $replaced = self::replaceTwigBlock($shell, 'content', $mergedContent);
        if ($replaced === null) {
            return $shell;
        }

        $mergedHead = self::mergeTwigHeadAssetsFromMids($fullTwigByMid);
        if ($mergedHead !== '') {
            $withHead = self::replaceTwigBlock($replaced, 'head', $mergedHead);
            if ($withHead !== null) {
                $replaced = $withHead;
            }
        }

        return $replaced;
    }

    /**
     * type/index 按 mid 合并 content 后，head 按 mid 分支挂各自样式/脚本。
     * 不可扁平去重拼接：发布开 pb_asset_bundle 时每 mid 是不同的 pb-page-*.css，
     * 扁平合并会让 /type/* 一次加载全部 mid 的合并包。
     *
     * @param array<int, string> $fullTwigByMid
     */
    private static function mergeTwigHeadAssetsFromMids(array $fullTwigByMid): string
    {
        if ($fullTwigByMid === []) {
            return '';
        }

        ksort($fullTwigByMid, SORT_NUMERIC);
        $mids = array_keys($fullTwigByMid);
        $out  = '';
        foreach ($mids as $i => $mid) {
            $head = self::extractTwigBlock($fullTwigByMid[$mid], 'head');
            $body = $head !== null ? rtrim($head) : '';
            if ($i === 0) {
                $out .= '{% if type.mid == ' . $mid . " %}\n" . $body . "\n";
            } else {
                $out .= '{% elseif type.mid == ' . $mid . " %}\n" . $body . "\n";
            }
        }
        $fallbackMid  = isset($fullTwigByMid[1]) ? 1 : $mids[0];
        $fallbackHead = self::extractTwigBlock($fullTwigByMid[$fallbackMid], 'head');
        $out .= '{% else %}' . "\n" . ($fallbackHead !== null ? rtrim($fallbackHead) : '') . "\n{% endif %}\n";

        return $out;
    }

    public static function extractTwigBlock(string $twig, string $blockName): ?string
    {
        $blockName = preg_replace('/[^a-z0-9_]/i', '', $blockName) ?? '';
        if ($blockName === '') {
            return null;
        }
        $pattern = '/\{%\s*block\s+' . $blockName . '\s*%\}\s*\n(.*?)\n\{%\s*endblock\s*%\}/s';
        if (!preg_match($pattern, $twig, $m)) {
            return null;
        }

        return $m[1];
    }

    public static function replaceTwigBlock(string $twig, string $blockName, string $inner): ?string
    {
        $blockName = preg_replace('/[^a-z0-9_]/i', '', $blockName) ?? '';
        if ($blockName === '') {
            return null;
        }
        $pattern     = '/(\{%\s*block\s+' . $blockName . '\s*%\}\s*\n).*?(\n\{%\s*endblock\s*%\})/s';
        $replacement = '{% block ' . $blockName . ' %}' . "\n" . $inner . "\n{% endblock %}";
        $out         = preg_replace($pattern, $replacement, $twig, 1);

        return is_string($out) ? $out : null;
    }
}
