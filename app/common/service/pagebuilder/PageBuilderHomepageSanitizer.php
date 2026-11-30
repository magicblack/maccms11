<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\ThemePreset;

/**
 * 首页 / page 步骤草稿形状（对齐 v10 `homepage.page` + 全 regions）。
 */
final class PageBuilderHomepageSanitizer
{
    public function __construct(private readonly PageBuilderBlockSanitizer $blocks)
    {
    }

    /**
     * @param array<string, mixed>      $data         step payload
     * @param array<string, mixed>|null $existingPage 草稿中已有 homepage.page（PB 仅提交 content 时保留 hero/channel 等）
     *
     * @return array<string, mixed>
     */
    public function sanitizeHomepageStep(array $data, ?array $existingPage = null): array
    {
        $page = isset($data['page']) && is_array($data['page']) ? $data['page'] : $data;
        if ($existingPage !== null) {
            $page = $this->mergeIncomingHomepagePage($page, $existingPage);
        }

        return [
            'page' => $this->sanitizeHomepagePage($page),
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existingPage
     *
     * @return array<string, mixed>
     */
    public function sanitizePageStep(string $route, array $data, ?array $existingPage = null): array
    {
        $route = $this->normalizeRoute($route);
        if ($route === PageRegistry::AUTH_MODAL_VIRTUAL_ROUTE) {
            return [];
        }
        $page = isset($data['page']) && is_array($data['page']) ? $data['page'] : $data;
        if ($route === 'index/index') {
            return $this->sanitizeHomepageStep($data, $existingPage);
        }

        if ($existingPage !== null) {
            $page = $this->mergeIncomingPbPage($page, $existingPage);
        }

        return [
            'page' => $this->sanitizePbPage($route, $page),
        ];
    }

    /**
     * 非首页 PB page 文档：保留 layout 元数据，逐 region 消毒 blocks。
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    public function sanitizePbPage(string $route, array $page): array
    {
        $route = $this->normalizeRoute($route);
        $meta  = PageRegistry::get($route);

        $out = [
            'template'  => (string) ($page['template'] ?? $route),
            'layout'    => (string) ($page['layout'] ?? 'base'),
            'page_type' => (string) ($page['page_type'] ?? ($meta['page_type'] ?? 'list')),
        ];
        if (isset($page['layout_mod']) && (string) $page['layout_mod'] !== '') {
            $out['layout_mod'] = (string) $page['layout_mod'];
        }
        if (isset($page['layout_compile']) && is_array($page['layout_compile'])) {
            $out['layout_compile'] = $page['layout_compile'];
        }
        if (isset($page['twig_sets']) && is_array($page['twig_sets'])) {
            $out['twig_sets'] = $page['twig_sets'];
        }
        if (!empty($page['extra_page_class'])) {
            $out['extra_page_class'] = (string) $page['extra_page_class'];
        }

        $regionsIn = isset($page['regions']) && is_array($page['regions']) ? $page['regions'] : [];
        $regions   = [];
        foreach (PageRegistry::regionNames() as $name) {
            $src = [];
            if (isset($regionsIn[$name]) && is_array($regionsIn[$name])) {
                $src = $regionsIn[$name];
            }
            $regions[$name] = $this->blocks->sanitizeBlocks($src);
        }
        $regions        = $this->applyGlobalBanner1Placement($route, $regions);
        $regions        = $this->relocateSearchVAd($route, $regions);
        $out['regions'] = $regions;
        $out['blocks']  = $regions['content'];

        return $out;
    }

    public function normalizeRoute(string $route): string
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

    /**
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>
     */
    public function extractPageForRoute(array $cfg, string $route): array
    {
        $route = $this->normalizeRoute($route);
        $pages = $cfg['pages'] ?? null;
        if (is_array($pages) && isset($pages[$route]) && is_array($pages[$route])) {
            return $pages[$route];
        }
        if ($route === 'index/index') {
            $page = $cfg['homepage']['page'] ?? null;
            if (is_array($page)) {
                return $page;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $cfg draft root
     *
     * @return array<mixed> 未消毒的 content blocks
     */
    public function extractContentBlocks(array $cfg): array
    {
        $page = $cfg['homepage']['page'] ?? null;
        if (!is_array($page)) {
            $pages = $cfg['pages'] ?? null;
            if (is_array($pages) && isset($pages['index/index']) && is_array($pages['index/index'])) {
                $page = $pages['index/index'];
            }
        }
        if (!is_array($page)) {
            return [];
        }
        if (isset($page['blocks']) && is_array($page['blocks'])) {
            return $page['blocks'];
        }
        if (isset($page['regions']['content']) && is_array($page['regions']['content'])) {
            return $page['regions']['content'];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     *
     * @return array<string, mixed>
     */
    private function mergeIncomingHomepagePage(array $incoming, array $existing): array
    {
        return $this->mergeIncomingPbPage($incoming, $existing);
    }

    /**
     * 仅显式出现在 payload 的 region 才覆盖；PB 编辑器通常只带 content。
     *
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     *
     * @return array<string, mixed>
     */
    private function mergeIncomingPbPage(array $incoming, array $existing): array
    {
        $regionsIn = isset($incoming['regions']) && is_array($incoming['regions']) ? $incoming['regions'] : null;
        $exRegions = isset($existing['regions']) && is_array($existing['regions']) ? $existing['regions'] : [];

        if ($regionsIn === null && isset($incoming['blocks']) && is_array($incoming['blocks'])) {
            $regionsIn = ['content' => $incoming['blocks']];
        }

        if ($regionsIn === null) {
            return $incoming;
        }

        $mergedRegions = [];
        foreach (PageRegistry::regionNames() as $name) {
            if (array_key_exists($name, $regionsIn)) {
                $incomingRegion = is_array($regionsIn[$name]) ? $regionsIn[$name] : [];
                if ($name === 'content' && isset($exRegions['content']) && is_array($exRegions['content'])) {
                    $mergedRegions[$name] = $this->mergeContentBlocks($incomingRegion, $exRegions['content']);
                } else {
                    $mergedRegions[$name] = $incomingRegion;
                }
            } elseif (isset($exRegions[$name])) {
                $mergedRegions[$name] = $exRegions[$name];
            } else {
                $mergedRegions[$name] = [];
            }
        }
        $incoming['regions'] = $mergedRegions;

        foreach (['template', 'layout', 'page_type', 'layout_mod', 'layout_compile', 'twig_sets', 'extra_page_class'] as $key) {
            if (!array_key_exists($key, $incoming) && array_key_exists($key, $existing)) {
                $incoming[$key] = $existing[$key];
            }
        }

        return $incoming;
    }

    /**
     * 版式种子补回已被 PB 自动保存剥空的 slots（按块下标 + component 对齐）。
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    public function rehydratePageSlotsFromPreset(array $page, string $presetId): array
    {
        $presetId = ThemePreset::normalizeId($presetId);
        if ($presetId === '') {
            return $page;
        }
        $seed = ThemePreset::readHomepageSeed($presetId);
        if ($seed === null) {
            return $page;
        }
        $seedContent = [];
        if (isset($seed['regions']['content']) && is_array($seed['regions']['content'])) {
            $seedContent = $seed['regions']['content'];
        } elseif (isset($seed['blocks']) && is_array($seed['blocks'])) {
            $seedContent = $seed['blocks'];
        }
        if ($seedContent === []) {
            return $page;
        }

        $regionsIn = isset($page['regions']) && is_array($page['regions']) ? $page['regions'] : [];
        $content   = [];
        if (isset($regionsIn['content']) && is_array($regionsIn['content'])) {
            $content = $regionsIn['content'];
        } elseif (isset($page['blocks']) && is_array($page['blocks'])) {
            $content = $page['blocks'];
        }
        if ($content === []) {
            return $page;
        }

        $fixed = $this->rehydrateBlockTreeFromSeed($content, $seedContent);
        if (isset($page['regions']) && is_array($page['regions'])) {
            $page['regions']['content'] = $fixed;
        }
        $page['blocks'] = $fixed;

        return $page;
    }

    /**
     * @param array<mixed> $incoming 元素未必是数组
     * @param array<mixed> $existing 元素未必是数组
     *
     * @return array<mixed>
     */
    private function mergeContentBlocks(array $incoming, array $existing): array
    {
        if ($incoming === []) {
            return $incoming;
        }

        $byId = [];
        foreach ($existing as $block) {
            if (!is_array($block)) {
                continue;
            }
            $id = (string) ($block['id'] ?? '');
            if ($id !== '') {
                $byId[$id] = $block;
            }
        }

        $out = [];
        foreach ($incoming as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $ex = null;
            $id = (string) ($block['id'] ?? '');
            if ($id !== '' && isset($byId[$id])) {
                $ex = $byId[$id];
            } elseif (isset($existing[$i]) && is_array($existing[$i])) {
                $ex = $existing[$i];
            }
            if ($ex !== null) {
                $block = $this->mergePbBlockShallow($block, $ex);
            }
            $out[] = $block;
        }

        return $out;
    }

    /**
     * 按「同组件第几个」配对：已保存页面里第 k 个 section 对种子里第 k 个 section，其它组件同理。
     * 种子增删、挪走别的块（如 theme_ads 移到 channel 区）都不会让 section 串位；两边结构一致时结果与按下标相同。
     *
     * @param array<mixed> $blocks     元素未必是数组
     * @param array<mixed> $seedBlocks 元素未必是数组
     *
     * @return list<array<mixed>>
     */
    private function rehydrateBlockTreeFromSeed(array $blocks, array $seedBlocks): array
    {
        /** @var array<string, list<array<mixed>>> $seedByComp */
        $seedByComp = [];
        foreach ($seedBlocks as $seed) {
            if (is_array($seed)) {
                $seedByComp[(string) ($seed['component'] ?? '')][] = $seed;
            }
        }
        /** @var array<string, int> $seen */
        $seen = [];
        $out  = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $comp        = (string) ($block['component'] ?? '');
            $k           = $seen[$comp] ?? 0;
            $seen[$comp] = $k + 1;
            if (isset($seedByComp[$comp][$k])) {
                $block = $this->mergePbBlockShallow($block, $seedByComp[$comp][$k]);
            }
            $out[] = $block;
        }

        return $out;
    }

    /**
     * @param array<mixed> $incoming
     * @param array<mixed> $existing
     *
     * @return array<mixed>
     */
    private function mergePbBlockShallow(array $incoming, array $existing): array
    {
        $inSlots = isset($incoming['slots']) && is_array($incoming['slots']) ? $incoming['slots'] : [];
        $exSlots = isset($existing['slots']) && is_array($existing['slots']) ? $existing['slots'] : [];

        if ($inSlots === [] && $exSlots !== []) {
            $incoming['slots'] = $exSlots;
        } elseif ($inSlots !== [] && $exSlots !== []) {
            $merged = [];
            foreach ($exSlots as $slotKey => $exChildren) {
                if (!is_array($exChildren)) {
                    continue;
                }
                $inChildren                = isset($inSlots[$slotKey]) && is_array($inSlots[$slotKey]) ? $inSlots[$slotKey] : [];
                $merged[(string) $slotKey] = $inChildren === []
                    ? $exChildren
                    : $this->mergeContentBlocks($inChildren, $exChildren);
            }
            foreach ($inSlots as $slotKey => $children) {
                if (!isset($merged[$slotKey]) && is_array($children)) {
                    $merged[(string) $slotKey] = $children;
                }
            }
            if ($merged !== []) {
                $incoming['slots'] = $merged;
            }
        }

        return $incoming;
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function sanitizeHomepagePage(array $page): array
    {
        $regionsIn = isset($page['regions']) && is_array($page['regions']) ? $page['regions'] : [];
        $regions   = [];
        foreach (PageRegistry::regionNames() as $name) {
            $src = [];
            if (isset($regionsIn[$name]) && is_array($regionsIn[$name])) {
                $src = $regionsIn[$name];
            } elseif ($name === 'content' && isset($page['blocks']) && is_array($page['blocks'])) {
                $src = $page['blocks'];
            }
            $regions[$name] = $this->blocks->sanitizeBlocks($src);
        }

        $regions = $this->relocateHomeChannelBannerAds($regions);
        $regions = $this->applyGlobalBanner1Placement('index/index', $regions);

        $content = $regions['content'];
        $out     = [
            'template'   => (string) ($page['template'] ?? 'index/index'),
            'layout'     => (string) ($page['layout'] ?? 'base'),
            'page_type'  => (string) ($page['page_type'] ?? 'home'),
            'layout_mod' => (string) ($page['layout_mod'] ?? 'home'),
            'regions'    => $regions,
            'blocks'     => $content,
        ];
        if (isset($page['layout_compile']) && is_array($page['layout_compile'])) {
            $out['layout_compile'] = $page['layout_compile'];
        }
        if (isset($page['twig_sets']) && is_array($page['twig_sets'])) {
            $out['twig_sets'] = $page['twig_sets'];
        }
        if (!empty($page['extra_page_class'])) {
            $out['extra_page_class'] = (string) $page['extra_page_class'];
        }

        return $out;
    }

    /**
     * 首页 Icon 广告：有 channel_strip 时固定在频道条之后；banner1 由 applyGlobalBanner1Placement 写入 header_decor（有装饰块时）或 hero 兜底。
     *
     * @param array<string, list<array<string, mixed>>> $regions
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function relocateHomeChannelBannerAds(array $regions): array
    {
        $icon1 = null;

        $pullHomeAds = function (array &$blocks) use (&$icon1): void {
            $kept = [];
            foreach ($blocks as $block) {
                if (!is_array($block) || ($block['component'] ?? '') !== 'theme_ads') {
                    $kept[] = $block;
                    continue;
                }
                $slot = (string) ($block['props']['slot'] ?? '');
                if ($slot === 'banner1') {
                    continue;
                }
                if ($slot === 'icon1' && $icon1 === null) {
                    $icon1 = $block;
                    continue;
                }
                $kept[] = $block;
            }
            $blocks = $kept;
        };

        $regions['hero']    ??= [];
        $regions['content'] ??= [];
        $regions['channel'] ??= [];

        $pullHomeAds($regions['hero']);
        $pullHomeAds($regions['content']);

        $strips = [];
        $other  = [];
        foreach ($regions['channel'] as $block) {
            if (($block['component'] ?? '') === 'channel_strip') {
                $strips[] = $block;
                continue;
            }
            if (($block['component'] ?? '') === 'theme_ads') {
                $slot = (string) ($block['props']['slot'] ?? '');
                if ($slot === 'banner1') {
                    continue;
                }
                if ($slot === 'icon1' && $icon1 === null) {
                    $icon1 = $block;
                    continue;
                }
            }
            $other[] = $block;
        }

        if ($icon1 === null) {
            $regions['channel'] = array_merge($strips, $other);

            return $regions;
        }

        if ($strips === []) {
            $regions['content'] = array_merge([$icon1], $regions['content']);
            $regions['channel'] = $other;

            return $regions;
        }

        $newChannel = array_merge($strips, $other);
        $insertAt   = count($strips);
        for ($i = count($newChannel) - 1; $i >= 0; $i--) {
            if (($newChannel[$i]['component'] ?? '') === 'channel_strip') {
                $insertAt = $i + 1;
                break;
            }
        }
        array_splice($newChannel, $insertAt, 0, [$icon1]);
        $regions['channel'] = $newChannel;

        return $regions;
    }

    /**
     * 视频搜索页：列表栏广告（ads.search_v）放在频道条下、横幅1 上（仍在 .pbs-wrap 内）。
     *
     * @param array<string, list<array<string, mixed>>> $regions
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function relocateSearchVAd(string $route, array $regions): array
    {
        if ($this->normalizeRoute($route) !== 'vod/search') {
            return $regions;
        }

        $searchV = null;
        $pull    = function (array &$blocks) use (&$searchV): void {
            $kept = [];
            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }
                if (($block['component'] ?? '') === 'theme_ads' && (string) ($block['props']['slot'] ?? '') === 'search_v') {
                    if ($searchV === null) {
                        $searchV = $block;
                    }
                    continue;
                }
                $kept[] = $block;
            }
            $blocks = $kept;
        };

        // channel 也要拉出来重排：保存时已经过一遍，发布物化（PageBuilderPackOverlay）还会再过一遍，
        // 第二遍 applyGlobalBanner1Placement 会把 banner1 重新插到 strip 后、search_v 前，不重排就颠倒了。
        foreach (PageRegistry::regionNames() as $name) {
            $blocks = $regions[$name] ?? [];
            $pull($blocks);
            $regions[$name] = $blocks;
        }

        if ($searchV === null) {
            return $regions;
        }

        $channel  = $regions['channel'] ?? [];
        $insertAt = count($channel);
        for ($i = 0; $i < count($channel); $i++) {
            if (($channel[$i]['component'] ?? '') === 'theme_ads' && (string) ($channel[$i]['props']['slot'] ?? '') === 'banner1') {
                $insertAt = $i;
                break;
            }
        }
        array_splice($channel, $insertAt, 0, [$searchV]);
        $regions['channel'] = $channel;

        return $regions;
    }

    /** 横幅1 在组件内展示、不挂频道条：详情简介上 / 播放页选集下等。 */
    private const IN_COMPONENT_BANNER_ROUTES = [
        'vod/detail',
        'vod/play',
        'manga/detail',
        'manga/play',
        'art/detail',
        'art/read',
        'topic/detail',
    ];

    /**
     * 横幅1：首页在 header_decor 内；列表页在 channel_strip 后；详情页在组件模板内。
     *
     * @param array<string, list<array<string, mixed>>> $regions
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function applyGlobalBanner1Placement(string $route, array $regions): array
    {
        $route = $this->normalizeRoute($route);
        foreach (PageRegistry::regionNames() as $name) {
            $regions[$name] = $this->stripBanner1FromBlocks($regions[$name] ?? []);
        }

        if (PageRegistry::isAuthPageRoute($route)) {
            return $regions;
        }
        if (PageRegistry::isImmersiveRoute($route)) {
            $regions['channel'] = [];

            return $regions;
        }
        $meta = PageRegistry::get($route);
        if ($meta !== null && ($meta['page_type'] ?? '') === 'member') {
            return $regions;
        }

        if ($this->isInComponentBannerRoute($route)) {
            $regions['channel'] = [];

            return $regions;
        }

        if (PageRegistry::isChannellessModuleHomeRoute($route)) {
            $regions['channel'] = [];
            if ($route === 'manga/index') {
                $regions['hero'] = $this->insertBanner1Near($regions['hero'] ?? [], 'manga_mosaic_hero', true);
            } elseif ($route === 'art/index') {
                $regions['hero'] = $this->insertBanner1Near($regions['hero'] ?? [], 'novel_genre_nav', false);
            }

            return $regions;
        }

        if ($route === 'index/index') {
            $regions['hero'] = $this->applyHomeHeaderDecorBanner1($regions['hero'] ?? []);

            return $regions;
        }

        $bannerBlock = [
            'component' => 'theme_ads',
            'props'     => ['slot' => 'banner1'],
        ];

        $channel  = $regions['channel'] ?? [];
        $hasStrip = false;
        foreach ($channel as $block) {
            if (($block['component'] ?? '') === 'channel_strip') {
                $hasStrip = true;
                break;
            }
        }
        if (!$hasStrip) {
            array_unshift($channel, [
                'component' => 'channel_strip',
                'props'     => ['compact' => true],
            ]);
        }

        $insertAt = 0;
        for ($i = count($channel) - 1; $i >= 0; $i--) {
            if (($channel[$i]['component'] ?? '') === 'channel_strip') {
                $insertAt = $i + 1;
                break;
            }
        }
        array_splice($channel, $insertAt, 0, [$bannerBlock]);
        $regions['channel'] = $channel;

        return $regions;
    }

    private function isInComponentBannerRoute(string $route): bool
    {
        return in_array($this->normalizeRoute($route), self::IN_COMPONENT_BANNER_ROUTES, true);
    }

    /**
     * 首页 hero：有 header_decor 时在装饰槽内展示 banner1（不再挂 channel 横条）；没有装饰块时 banner1 放在 hero 最前。
     *
     * @param array<mixed> $hero
     *
     * @return list<array<string, mixed>>
     */
    private function applyHomeHeaderDecorBanner1(array $hero): array
    {
        $out      = [];
        $hasDecor = false;
        foreach ($hero as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['component'] ?? '') === 'header_decor') {
                $hasDecor              = true;
                $props                 = isset($block['props']) && is_array($block['props']) ? $block['props'] : [];
                $props['show_banner1'] = true;
                $block['props']        = $props;
            }
            $out[] = $block;
        }

        return $hasDecor ? $out : $this->insertBanner1Near($out, 'header_decor', true);
    }

    /**
     * 在 $component 之前或之后插入 banner1；找不到 $component 时放在最前。
     *
     * @param array<mixed> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function insertBanner1Near(array $blocks, string $component, bool $after): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (is_array($block)) {
                $out[] = $block;
            }
        }
        $insertAt = 0;
        foreach ($out as $i => $block) {
            if (($block['component'] ?? '') === $component) {
                $insertAt = $after ? $i + 1 : $i;
                break;
            }
        }
        array_splice($out, $insertAt, 0, [[
            'component' => 'theme_ads',
            'props'     => ['slot' => 'banner1'],
        ]]);

        return $out;
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function stripBanner1FromBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['component'] ?? '') === 'theme_ads' && (string) ($block['props']['slot'] ?? '') === 'banner1') {
                continue;
            }
            if (isset($block['slots']) && is_array($block['slots'])) {
                $slots = [];
                foreach ($block['slots'] as $slotKey => $children) {
                    if (!is_array($children)) {
                        continue;
                    }
                    $slots[(string) $slotKey] = $this->stripBanner1FromBlocks($children);
                }
                $block['slots'] = $slots;
            }
            $out[] = $block;
        }

        return $out;
    }
}
