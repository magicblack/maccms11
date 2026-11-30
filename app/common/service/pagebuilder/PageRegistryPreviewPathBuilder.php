<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\service\seo\LegacyIndexLinkResolver;
use app\common\service\UrlRuleService;

/**
 * 搭建器预览 iframe 路径：走 v11 现行地址，避免 index.php 旧链 301 到 :80 且丢 td_preview。
 */
final class PageRegistryPreviewPathBuilder
{
    /** @var array<string, string> */
    private const DIRECT_PATH = [
        'map/index'      => '/map',
        'plot/index'     => '/plot',
        'gbook/index'    => '/gbook',
        'topic/index'    => '/topic',
        'actor/index'    => '/actor',
        'role/index'     => '/role',
        'website/index'  => '/website',
        'art/index'      => '/art',
        'manga/index'    => '/manga',
        'vod/index'      => '/vod',
        'live/show'      => '/live',
        'live/index'     => '/live',
        'label/rank'     => '/label/rank',
        'vod/search_hub' => '/search',
        'special/index'  => '/special',
    ];

    public function __construct(
        private readonly LegacyIndexLinkResolver $legacyIndexLinkResolver,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    public function build(string $route): string
    {
        $route = PageRegistry::normalizeRoute($route);
        if ($route === PageRegistry::AUTH_MODAL_VIRTUAL_ROUTE || $route === 'index/index') {
            return '/';
        }

        $meta = PageRegistry::get($route);
        if ($meta === null) {
            return '/';
        }

        $params = isset($meta['preview']['params']) && is_array($meta['preview']['params'])
            ? $meta['preview']['params']
            : [];
        $params = PageRegistry::resolvePreviewParamsId($meta, $params);

        // 无可用分类/内容 id 时勿拼 /type/0 或详情 0 → 致命 404；回落到模块首页空壳
        $softIndex = $this->softModuleIndexPath($route, $params);
        if ($softIndex !== null) {
            return $softIndex;
        }

        $artRead = $this->artReadPreviewPath($route, $params);
        if ($artRead !== null) {
            return $artRead;
        }

        $legacyRel = $this->legacyRelativePath($meta, $params);
        $query     = $this->legacyQuery($params);
        $resolved  = $this->legacyIndexLinkResolver->resolve($legacyRel, $query);
        if ($resolved !== null) {
            if (isset($resolved['fixed_path'])) {
                return $this->normalizePath((string) $resolved['fixed_path']);
            }
            $built = $this->urlRuleService->buildFromResolved(
                (string) $resolved['type'],
                (array) $resolved['params'],
            );
            if ($built !== null) {
                $q = $resolved['query'];
                if ($q !== []) {
                    $built .= '?' . http_build_query($q);
                }

                return $this->normalizePath($built);
            }
        }

        $contentUrl = $this->contentUrlFallback($route, $meta, $params);
        if ($contentUrl !== null && $contentUrl !== '') {
            return $this->normalizePath($contentUrl);
        }

        $direct = $this->directPath($route, $params);
        if ($direct !== null) {
            return $direct;
        }

        $typeList = $this->typeListPreviewPath($route, $params);
        if ($typeList !== null) {
            return $typeList;
        }

        return $this->normalizePath('/' . $legacyRel);
    }

    /**
     * legacy 解析失败时，用现行 url_rule 直接拼详情/播放地址（避免回落成 `/art/detail` 这类 404）。
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $params
     */
    private function contentUrlFallback(string $route, array $meta, array $params): ?string
    {
        if (!isset($params['id'])) {
            return null;
        }
        $id     = (int) $params['id'];
        $module = (string) ($meta['module'] ?? '');
        $action = (string) ($meta['action'] ?? '');
        if ($id < 1) {
            return null;
        }

        $type = null;
        if ($module === 'vod' && $action === 'detail') {
            $type = 'vod';
        } elseif ($module === 'vod' && $action === 'play') {
            $type = 'play';
        } elseif ($module === 'art' && $action === 'detail') {
            $type = 'art';
        } elseif ($module === 'art' && $action === 'read') {
            return null;
        } elseif ($module === 'manga' && $action === 'detail') {
            $type = 'manga';
        } elseif ($module === 'manga' && $action === 'play') {
            $type = 'manga_chapter';
        } elseif ($module === 'actor' && $action === 'detail') {
            $type = 'actor';
        } elseif ($module === 'website' && $action === 'detail') {
            $type = 'website';
        } elseif ($module === 'topic' && $action === 'detail') {
            $type = 'topic';
        }
        if ($type === null) {
            return null;
        }

        $buildParams = ['id' => $id];
        if ($type === 'play' || $type === 'manga_chapter') {
            $buildParams['sid'] = max(1, (int) ($params['sid'] ?? 1));
            $buildParams['nid'] = max(1, (int) ($params['nid'] ?? 1));
        }
        $aliasType = $type === 'manga_chapter' ? 'manga' : $type;
        $en        = $this->urlRuleService->resolveAlias($aliasType, $id, '');
        if ($en !== '') {
            $buildParams['en'] = $en;
        }

        try {
            return $this->urlRuleService->build($type, $buildParams);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $params
     */
    private function legacyRelativePath(array $meta, array $params): string
    {
        $path = 'index.php/' . $meta['module'] . '/' . $meta['action'];
        foreach ($params as $key => $val) {
            if ($val === '' || $val === null) {
                continue;
            }
            $path .= '/' . rawurlencode((string) $key) . '/' . rawurlencode((string) $val);
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, string>
     */
    private function legacyQuery(array $params): array
    {
        $out = [];
        foreach (['wd', 'ac'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                $out[$key] = (string) $params[$key];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function directPath(string $route, array $params): ?string
    {
        if (isset(self::DIRECT_PATH[$route])) {
            return self::DIRECT_PATH[$route];
        }

        if ($route === 'user/findpass_msg') {
            $ac = isset($params['ac']) ? (string) $params['ac'] : 'email';

            return '/user/findpass?' . http_build_query(['ac' => $ac]);
        }

        if (preg_match('#^[a-z0-9_]+/[a-z0-9_]+$#', $route) === 1) {
            if (isset($params['id']) || isset($params['sid'])) {
                return null;
            }

            return '/' . $route;
        }

        return null;
    }

    /**
     * v10 `vod/show` 等分类列表预览：优先现行 `/type/…`，无库记录时仍给出可打开的占位路径。
     *
     * @param array<string, mixed> $params
     */
    private function typeListPreviewPath(string $route, array $params): ?string
    {
        if (preg_match('#^(vod|art|actor|website|manga)/(show|type)$#', $route) !== 1 || !isset($params['id'])) {
            return null;
        }
        $id = (int) $params['id'];
        if ($id < 1) {
            // 无可用分类：回落模块首页，避免 /type/0 或停用种子 404
            $module   = explode('/', $route, 2)[0];
            $fallback = ['vod' => '/vod', 'art' => '/art', 'manga' => '/manga', 'actor' => '/actor', 'website' => '/website'][$module] ?? null;

            return $fallback !== null ? $this->normalizePath($fallback) : null;
        }

        $en = $this->urlRuleService->realTypeEnFromSegment((string) $params['id']);
        if ($en === null) {
            $en = (string) $id;
        }

        try {
            $built = $this->urlRuleService->build('type', ['en' => $en]);
            if ($built !== '') {
                return $this->normalizePath($built);
            }
        } catch (\Throwable) {
        }

        return $this->normalizePath('/type/' . rawurlencode($en) . '.html');
    }

    /**
     * v11 文章阅读页：`/art/{id}/{page}`（非详情 `url_rule.art`、亦非 `/art/read`）。
     *
     * @param array<string, mixed> $params
     */
    private function artReadPreviewPath(string $route, array $params): ?string
    {
        if ($route !== 'art/read' || !isset($params['id'])) {
            return null;
        }
        $id = (int) $params['id'];
        if ($id < 1) {
            return null;
        }
        $page = isset($params['page']) ? max(1, (int) $params['page']) : 1;

        return $this->normalizePath('/art/' . $id . '/' . $page);
    }


    /**
     * 预览种子无效（停用分类/回收内容且无回退项）时，用模块列表首页代替致命 404。
     *
     * @param array<string, mixed> $params
     */
    private function softModuleIndexPath(string $route, array $params): ?string
    {
        $needsId = preg_match('#^(vod|art|actor|website|manga)/(show|type|detail|play|read|down)$#', $route) === 1
            || preg_match('#^(topic|plot|role|live)/(detail|play)$#', $route)                                === 1;
        if (!$needsId) {
            return null;
        }
        $id = isset($params['id']) ? (int) $params['id'] : 0;
        if ($id > 0) {
            return null;
        }
        $module = explode('/', $route, 2)[0];
        $map    = [
            'vod'     => '/vod',
            'art'     => '/art',
            'manga'   => '/manga',
            'actor'   => '/actor',
            'website' => '/website',
            'topic'   => '/topic',
            'plot'    => '/plot',
            'role'    => '/role',
            'live'    => '/live',
        ];

        return isset($map[$module]) ? $this->normalizePath($map[$module]) : $this->normalizePath('/');
    }

    private function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        return $path;
    }
}
