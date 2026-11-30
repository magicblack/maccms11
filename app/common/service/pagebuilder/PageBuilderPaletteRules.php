<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 按 page_type + module 计算左侧组件库白名单（规则参考 v10 PageBuilderKit::paletteForPageType，
 * 不依赖 maccms10-fork 运行时）。
 */
final class PageBuilderPaletteRules
{
    /**
     * @return list<string>
     */
    public static function allowedComponentIds(string $pageType, string $module = ''): array
    {
        $pageType = strtolower(trim($pageType));
        $module   = strtolower(trim($module));

        $chrome   = ['site_nav', 'site_footer', 'bottom_nav', 'header_decor', 'channel_strip', 'ads_grid', 'friend_links'];
        $layout   = ['section', 'columns', 'grid', 'spacer', 'sec_heading'];
        $carousel = ['filmstrip_layout', 'vod_carousel', 'carousel-compact', 'carousel-fullbleed'];
        $list     = [
            'content_feed', 'rank_feed', 'vod_list', 'art_list', 'manga_list', 'topic_list',
            'live_list', 'website_list', 'actor_list', 'role_list', 'gbook_list', 'rank_list', 'rank_inline', 'rank_card',
            'breadcrumb', 'filter_chips',
        ];
        $play   = ['vod_player', 'live_player', 'manga_player', 'novel_player', 'novel_chapter_catalog', 'popedom_gate'];
        $member = ['section', 'spacer'];

        return match ($pageType) {
            'home' => array_values(array_unique(array_merge($layout, $carousel, [
                'ads_grid',
                'content_feed', 'rank_feed', 'rank_list', 'rank_inline', 'rank_card',
                'filter_chips',
                'friend_links',
            ]))),
            'list' => self::narrowAllowedByModule(array_merge(
                $chrome,
                $layout,
                $list,
                $module === 'manga' ? [
                    'manga_mosaic_hero', 'manga_genre_nav', 'manga_home_spotlight',
                    'manga_home_row', 'manga_home_rank',
                ] : [],
                $module === 'art' ? [
                    'novel_home_banner', 'novel_genre_nav', 'novel_home_dock', 'novel_home_rank',
                    'novel_home_grid', 'novel_home_row', 'novel_home_zone',
                ] : [],
            ), $module, $pageType),
            'detail' => self::narrowAllowedByModule(array_merge($chrome, $layout, [
                'vod_detail', 'art_detail', 'manga_detail', 'topic_detail',
                'actor_detail', 'role_detail', 'website_detail',
                'content_feed', 'rank_list', 'rank_inline', 'rank_card', 'comment_block',
                'cinema_detail_stage', 'media_intro_panel', 'media_related_panel',
                'detail_intro_block', 'dt_header', 'vod_cast_panel',
            ]), $module, $pageType),
            'play', 'read' => self::narrowAllowedByModule(array_merge($chrome, $layout, $play, [
                'content_feed', 'rank_list', 'comment_block',
            ]), $module, $pageType),
            'member' => self::narrowAllowedByModule(array_merge($chrome, $layout, $member, [
                'section', 'grid', 'spacer',
            ]), $module, $pageType),
            'rank' => self::narrowAllowedByModule(array_merge($chrome, $layout, [
                'rank_board', 'rank_list', 'rank_card', 'rank_inline', 'rank_theme_boards',
                'np2_rank_board', 'rank_period_board', 'rank_feed', 'section',
            ]), $module, $pageType),
            'gbook' => self::narrowAllowedByModule(array_merge($chrome, $layout, [
                'gbook_form', 'gbook_list', 'section',
            ]), $module, $pageType),
            'map' => self::narrowAllowedByModule(array_merge($chrome, $layout, [
                'map_filters', 'map_update_row', 'section',
            ]), $module, $pageType),
            'gate' => self::narrowAllowedByModule(array_merge($chrome, [
                'section', 'spacer', 'popedom_gate',
            ]), $module, $pageType),
            'special' => self::narrowAllowedByModule(array_merge($chrome, $layout, [
                'dt_header', 'detail_intro_block', 'content_feed', 'section',
            ]), $module, $pageType),
            default => self::narrowAllowedByModule(array_merge($chrome, $layout, $list), $module, $pageType),
        };
    }

    /**
     * 首页频道条：可出现在组件库但不允许拖入正文。
     *
     * @return list<string>
     */
    public static function selectOnlyForPageType(string $pageType): array
    {
        return strtolower(trim($pageType)) === 'home' ? ['channel_strip'] : [];
    }

    /**
     * @param list<string> $allowed
     *
     * @return list<string>
     */
    private static function narrowAllowedByModule(array $allowed, string $module, string $pageType): array
    {
        $module   = strtolower(trim($module));
        $pageType = strtolower(trim($pageType));
        if ($module === '' || $module === 'index' || $pageType === 'home') {
            return array_values(array_unique($allowed));
        }

        $shared = [
            'site_nav', 'site_footer', 'bottom_nav', 'header_decor', 'channel_strip', 'ads_grid', 'friend_links',
            'section', 'columns', 'grid', 'spacer', 'sec_heading',
            'breadcrumb', 'filter_chips',
            'content_feed',
            'rank_feed', 'rank_list', 'rank_inline', 'rank_card', 'rank_board', 'rank_theme_boards',
            'np2_rank_board', 'rank_period_board',
            'comment_block', 'popedom_gate',
        ];

        $familyExact = [
            'manga' => [
                'manga_list', 'manga_detail', 'manga_player',
                'manga_mosaic_hero', 'manga_genre_nav', 'manga_home_spotlight',
                'manga_home_row', 'manga_home_rank',
                'media_intro_panel', 'media_related_panel', 'detail_intro_block',
            ],
            'art' => [
                'art_list', 'art_detail',
                'novel_player', 'novel_chapter_catalog',
                'novel_home_banner', 'novel_genre_nav', 'novel_home_dock', 'novel_home_rank',
                'novel_home_grid', 'novel_home_row', 'novel_home_zone',
                'detail_intro_block', 'dt_header',
            ],
            'vod' => [
                'vod_list', 'vod_detail', 'vod_player', 'vod_carousel', 'vod_cast_panel', 'vod_list_np2',
                'filmstrip_layout', 'carousel-compact', 'carousel-fullbleed',
                'cinema_detail_stage', 'media_intro_panel', 'media_related_panel',
                'detail_intro_block', 'dt_header', 'topic_list',
            ],
            'actor'   => ['actor_list', 'actor_detail'],
            'role'    => ['role_list', 'role_detail'],
            'website' => ['website_list', 'website_detail'],
            'topic'   => ['topic_list', 'topic_detail', 'dt_header', 'detail_intro_block'],
            'special' => ['topic_list', 'topic_detail', 'dt_header', 'detail_intro_block', 'content_feed'],
            'plot'    => ['topic_list', 'topic_detail', 'dt_header', 'detail_intro_block'],
            'live'    => ['live_list', 'live_player'],
            'label'   => ['rank_board', 'rank_list', 'rank_card', 'rank_inline', 'rank_theme_boards', 'np2_rank_board', 'rank_period_board'],
            'gbook'   => ['gbook_form', 'gbook_list'],
            'map'     => ['map_filters', 'map_update_row'],
            'user'    => [],
            'comment' => ['comment_block'],
        ];

        if (!isset($familyExact[$module])) {
            return array_values(array_unique($allowed));
        }

        $family    = array_flip($familyExact[$module]);
        $sharedMap = array_flip($shared);
        $out       = [];
        foreach ($allowed as $id) {
            $id = (string) $id;
            if ($id === '') {
                continue;
            }
            if (isset($sharedMap[$id]) || isset($family[$id])) {
                $out[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array<string, list<string>> route => allowed component ids
     */
    public static function allowlistByEditableRoutes(): array
    {
        $out = [];
        foreach (PageRegistry::routes() as $meta) {
            $route = (string) $meta['route'];
            if ($route === '' || !PageRegistry::isEditableRoute($route)) {
                continue;
            }
            $ids         = self::allowedComponentIds((string) $meta['page_type'], (string) $meta['module']);
            $selectOnly  = self::selectOnlyForPageType((string) $meta['page_type']);
            $out[$route] = array_values(array_unique(array_merge($ids, $selectOnly)));
        }

        return $out;
    }
}
