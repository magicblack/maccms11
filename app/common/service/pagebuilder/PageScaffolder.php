<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\ThemePreset;

/**
 * 按 PageRegistry 为草稿生成可编辑路由的 page JSON（对齐 v10 `PageScaffolder` 草稿形状）。
 * L1：不写主题包 html/*.json / twig（L3b 全量 sync + L2 编译另行闭合）。
 */
final class PageScaffolder
{
    /**
     * @return array<string, array<string, mixed>> route => page
     */
    public function buildEditablePagesConfig(string $presetId, string $themeDir = ''): array
    {
        $presetId = ThemePreset::normalizeId($presetId);
        $pages    = [];
        foreach (PageRegistry::routes() as $meta) {
            if (!PageRegistry::isEditableRoute($meta['route'])) {
                continue;
            }
            $route = (string) $meta['route'];
            $page  = $this->defaultPageForRoute($route, $presetId, $themeDir);
            if ($page !== []) {
                $pages[$route] = $page;
            }
        }

        return $pages;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultPageForRoute(string $route, string $presetId = '', string $themeDir = ''): array
    {
        $route    = PageRegistry::normalizeRoute($route);
        $presetId = ThemePreset::normalizeId($presetId !== '' ? $presetId : ThemePreset::DEFAULT_ID);

        if ($route === 'index/index') {
            return $this->homepageFromPreset($presetId);
        }

        if (PageRegistry::isAuthPageRoute($route)) {
            return $this->authPage($route);
        }

        $meta = PageRegistry::get($route);
        if ($meta === null) {
            return [];
        }

        return $this->stubPageForMeta($meta, $route, $presetId);
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function stubPageForMeta(array $meta, string $route, string $presetId): array
    {
        $pageType = (string) ($meta['page_type'] ?? 'list');
        $module   = (string) ($meta['module'] ?? '');
        $action   = (string) ($meta['action'] ?? '');

        $regions   = $this->emptyRegions();
        $layout    = 'base';
        $layoutMod = $pageType;
        $scaffold  = ThemePreset::scaffoldFlags($presetId);

        if (!PageRegistry::isImmersiveRoute($route) && !PageRegistry::isAuthPageRoute($route)) {
            $regions['site_header'] = [$this->block('site_nav')];
            $regions['footer']      = $this->defaultFooterBlocks($presetId);
        }

        switch ($pageType) {
            case 'home':
                break;
            case 'list':
                if ($module === 'manga' && $action === 'index') {
                    $fromSeed = $this->pageFromRouteSeed($route, $presetId);
                    if ($fromSeed !== null) {
                        return $fromSeed;
                    }
                    return $this->finalizePage($route, 'list', $layout, 'manga-home', $this->mangaIndexRegions($presetId));
                }
                if ($module === 'art' && $action === 'index') {
                    $fromSeed = $this->pageFromRouteSeed($route, $presetId);
                    if ($fromSeed !== null) {
                        return $fromSeed;
                    }
                    return $this->finalizePage($route, 'list', $layout, 'novel-home', $this->novelIndexRegionsFallback($presetId));
                }
                // vod/art/manga show + topic index：读 _shared/<route>.json 种子（含分页后 theme_ads）
                if (
                    ($module === 'vod' && in_array($action, ['index', 'show'], true))
                    || (in_array($module, ['art', 'manga'], true) && $action === 'show')
                    || ($module === 'topic' && $action === 'index')
                ) {
                    $fromSeed = $this->pageFromRouteSeed($route, $presetId);
                    if ($fromSeed !== null) {
                        return $fromSeed;
                    }
                }
                $layoutMod = 'list';
                if (!in_array($action, ['search', 'search_hub'], true)) {
                    $regions['channel'] = [$this->block('channel_strip', ['compact' => true])];
                }
                if ($module === 'vod' && $action === 'show') {
                    $regions['content'] = [
                        $this->block('filter_panel', ['preset' => 'vod_show']),
                        $this->sectionWithListBody($module, $action, $route, true),
                    ];
                } elseif ($module === 'art' && $action === 'show') {
                    $regions['content'] = [
                        $this->block('filter_panel', ['preset' => 'art_show']),
                        $this->sectionWithListBody($module, $action, $route, true),
                        $this->block('theme_ads', ['slot' => 'all']),
                    ];
                } elseif ($module === 'manga' && $action === 'show') {
                    $regions['content'] = [
                        $this->block('filter_panel', ['preset' => 'manga_show']),
                        $this->sectionWithListBody($module, $action, $route, true),
                        $this->block('theme_ads', ['slot' => 'all']),
                    ];
                } elseif ($module === 'vod' && $action === 'type') {
                    $regions['content'] = [
                        $this->block('filter_chips', ['flag' => 'show']),
                        $this->sectionWithListBody($module, $action, $route, true),
                    ];
                } elseif ($module === 'vod' && $action === 'search') {
                    $regions['content'] = [
                        $this->block('theme_ads', ['slot' => 'search_v']),
                        $this->block('filter_panel', ['preset' => 'vod_search']),
                        $this->sectionWithListBody($module, $action, $route, true),
                    ];
                } else {
                    $content = [
                        $this->sectionWithListBody(
                            $module,
                            $action,
                            $route,
                            in_array($action, ['type', 'show', 'search'], true)
                                || ($module === 'vod' && $action === 'index')
                                || ($module === 'topic' && $action === 'index')
                                || ($module === 'actor' && $action === 'index'),
                        ),
                    ];
                    if ($module === 'actor' && $action === 'index') {
                        $content[] = $this->block('sec_heading', [
                            'title'      => '本周热门',
                            'title_lang' => 'string_bzph',
                        ]);
                        $content[] = $this->sectionWithBody('', [
                            $this->block('actor_list', ['num' => 12, 'by' => 'hits_week']),
                        ], ['variant' => 'plain']);
                    }
                    $regions['content'] = $content;
                }
                if (!empty($scaffold['list_sidebar_rank'])
                    && in_array($action, ['type', 'show', 'index', 'search'], true)) {
                    $regions['sidebar'] = [$this->sectionWithRank()];
                }
                break;
            case 'detail':
                $fromSeed = $this->pageFromRouteSeed($route, $presetId);
                if ($fromSeed !== null) {
                    return $fromSeed;
                }
                $layoutMod = in_array($module, ['actor', 'role', 'website', 'topic'], true) ? 'list' : 'detail';
                if ($module === 'vod') {
                    $regions['content'] = [
                        $this->block('vod_detail', ['show_intro' => true]),
                        $this->block('media_related_panel', [
                            'num'        => 10,
                            'relation'   => true,
                            'context'    => 'detail',
                            'by'         => 'hits',
                            'title'      => '相关推荐',
                            'title_lang' => 'string_xgtj',
                        ]),
                    ];
                    $regions['sidebar'] = [];
                } elseif ($detailBlocks = $this->detailContentBlocks($module)) {
                    $regions['content'] = $detailBlocks;
                    $regions['sidebar'] = [];
                } else {
                    $listComp           = $this->listComponentForModule($module);
                    $regions['content'] = [
                        $this->sectionWithBody('', [
                            $this->block($listComp, [
                                'num'    => 12,
                                'by'     => 'hits',
                                'render' => 'grid',
                                'type'   => 0,
                            ]),
                        ]),
                    ];
                    if (!empty($scaffold['detail_sidebar_rank'])) {
                        $regions['sidebar'] = [$this->sectionWithRank()];
                    }
                    break;
                }
                if (!empty($scaffold['detail_sidebar_rank'])) {
                    $regions['sidebar'] = [$this->sectionWithRank()];
                }
                break;
            case 'play':
                if ($module === 'manga') {
                    $layoutMod              = 'solo';
                    $regions['site_header'] = [];
                    $regions['footer']      = [];
                } else {
                    $layoutMod = 'play';
                }
                $regions['content'] = $this->playContentBlocks($module);
                break;
            case 'read':
                $layoutMod              = 'solo';
                $regions['site_header'] = [];
                $regions['footer']      = [];
                if ($module === 'art') {
                    $regions['content'] = [
                        $this->block('novel_player', []),
                        $this->block('novel_chapter_catalog', []),
                    ];
                } else {
                    $regions['content'] = [$this->block('section', ['title' => '阅读', 'variant' => 'plain'])];
                }
                break;
            case 'member':
                $layoutMod          = 'member';
                $regions['content'] = $this->memberContentStub($route);
                break;
            case 'rank':
                $layoutMod          = 'rank';
                $regions['content'] = [
                    $this->block('sec_heading', ['title' => '排行榜', 'title_lang' => 'string_rank']),
                    $this->block('rank_theme_boards', []),
                ];
                break;
            case 'gbook':
                $layoutMod          = 'gbook';
                $regions['content'] = [
                    $this->block('sec_heading', ['title' => '留言板', 'title_lang' => 'string_gbook_board']),
                    $this->block('gbook_form', []),
                    $this->block('gbook_list', ['paging' => true]),
                ];
                break;
            default:
                $regions['content'] = [$this->block('section', ['title' => '', 'variant' => 'plain'])];
                break;
        }

        if (PageRegistry::isImmersiveRoute($route)) {
            $regions = PageRegistry::applyImmersivePageRegions($regions);
        }

        return $this->finalizePage($route, $pageType, $layout, $layoutMod, $regions);
    }

    /**
     * @return array<string, mixed>
     */
    private function homepageFromPreset(string $presetId): array
    {
        $seed = ThemePreset::readHomepageSeed($presetId);
        if ($seed === null) {
            return [
                'template'   => 'index/index',
                'layout'     => 'base',
                'page_type'  => 'home',
                'layout_mod' => 'home',
                'regions'    => $this->emptyRegions(),
            ];
        }

        $page = [
            'template'   => (string) ($seed['template'] ?? 'index/index'),
            'layout'     => (string) ($seed['layout'] ?? 'base'),
            'page_type'  => (string) ($seed['page_type'] ?? 'home'),
            'layout_mod' => (string) ($seed['layout_mod'] ?? 'home'),
        ];
        if (isset($seed['regions']) && is_array($seed['regions'])) {
            $page['regions'] = $seed['regions'];
        } else {
            $page['regions'] = array_merge($this->emptyRegions(), [
                'content' => is_array($seed['blocks'] ?? null) ? $seed['blocks'] : [],
            ]);
        }
        if (isset($seed['layout_compile']) && is_array($seed['layout_compile'])) {
            $page['layout_compile'] = $seed['layout_compile'];
        }
        if (isset($seed['twig_sets']) && is_array($seed['twig_sets'])) {
            $page['twig_sets'] = $seed['twig_sets'];
        }
        if (!empty($seed['extra_page_class'])) {
            $page['extra_page_class'] = (string) $seed['extra_page_class'];
        }
        $content = $page['regions']['content'] ?? [];
        if (is_array($content)) {
            $page['blocks'] = $content;
        }

        $footer                    = $page['regions']['footer'] ?? [];
        $page['regions']['footer'] = PageBuilderFooterNormalizer::normalizeFooterBlocks(
            is_array($footer) ? array_values($footer) : [],
            $this->footerNormalizeOpts($presetId),
        );

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function authPage(string $route): array
    {
        $panel = PageRegistry::authPagePanelForRoute($route);
        if ($panel === '') {
            $panel = 'login';
        }
        $regions            = $this->emptyRegions();
        $regions['content'] = [
            $this->block('auth_page', [
                'panel'         => $panel,
                'expand_invite' => $route === 'user/login',
            ]),
        ];

        return $this->finalizePage($route, 'member', 'auth', 'auth', $regions);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function memberContentStub(string $route): array
    {
        if ($route === 'user/index') {
            return $this->memberShellBlocks('index', '个人中心', [$this->block('user_member_hub', [])], true);
        }
        if ($route === 'user/login') {
            return [];
        }
        if ($route === 'user/pay') {
            return $this->memberShellBlocks('orders', '确认订单', [
                [
                    'type' => 'include',
                    'path' => 'page-builder-components/_shared/pay_confirm.twig',
                ],
            ]);
        }

        $shellPages = [
            'user/plays' => ['plays', '播放记录', [
                $this->block('member_filter_tabs', ['preset' => 'plays', 'active_mid' => 0]),
                $this->block('plays_list', ['show_clear' => true]),
            ]],
            'user/favs' => ['favs', '我的收藏', [
                $this->block('member_filter_tabs', ['preset' => 'favs', 'active_mid' => 0]),
                $this->block('favs_list', []),
            ]],
            'user/info'     => ['info', '资料修改', [$this->block('user_info_panel', [])]],
            'user/notify'   => ['notify', '消息中心', [$this->block('user_notify_panel', [])]],
            'user/orders'   => ['orders', '充值记录', [$this->block('order_list', [])]],
            'user/cards'    => ['cards', '卡密充值', [$this->block('cards_list', [])]],
            'user/benefits' => ['benefits', '会员权益', [$this->block('benefits_panel', ['variant' => 'default'])]],
            'user/upgrade'  => ['upgrade', '充值中心', [
                $this->block('pay_shell', ['default_tab' => 'upgrade', 'variant' => 'default']),
            ]],
            'user/buy' => ['upgrade', '充值中心', [
                $this->block('pay_shell', ['default_tab' => 'recharge', 'variant' => 'default']),
            ]],
            'user/dynamics'    => ['dynamics', '我的圈子', [$this->block('user_social_panel', [])]],
            'user/checkin'     => ['checkin', '每日签到', [$this->block('user_checkin_panel', [])]],
            'user/invite'      => ['invite', '邀请好友', [$this->block('user_invite_panel', [])]],
            'user/plog'        => ['plog', '积分记录', [$this->block('user_plog_panel', [])]],
            'user/mall'        => ['mall', '金币商城', [$this->block('user_mall_panel', [])]],
            'user/mall_orders' => ['mall', '金币商城', [$this->block('user_mall_panel', [])]],
            'user/bind'        => ['bind', '账号绑定', [$this->block('user_bind_panel', [])]],
            'user/unbind'      => ['info', '账号解绑', [$this->block('user_unbind_panel', [])]],
            'user/cash'        => ['cash', '积分提现', [$this->block('user_cash_panel', [])]],
        ];

        if (isset($shellPages[$route])) {
            [$active, $title, $body] = $shellPages[$route];
            // ：充值/VIP 页 v10 游客可看；require_login 挡 SSR 会只剩「请先登录」壳（像跳回会员中心）
            $guestOk = in_array($route, ['user/buy', 'user/upgrade'], true);

            return $this->memberShellBlocks($active, $title, $body, false, !$guestOk);
        }

        return [
            $this->block('sec_heading', ['title' => '会员中心']),
            $this->block('section', ['title' => '', 'variant' => 'plain']),
        ];
    }

    /**
     * @param list<array<string, mixed>> $bodyBlocks
     *
     * @return list<array<string, mixed>>
     */
    private function memberShellBlocks(string $active, string $title, array $bodyBlocks, bool $showHub = false, bool $requireLogin = true): array
    {
        return [
            [
                'component' => 'member_shell',
                'props'     => [
                    'active'        => $active,
                    'title'         => $title,
                    'show_hub'      => $showHub,
                    'require_login' => $requireLogin,
                ],
                'slots' => ['body' => $bodyBlocks],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $regions
     *
     * @return array<string, mixed>
     */
    private function finalizePage(
        string $route,
        string $pageType,
        string $layout,
        string $layoutMod,
        array $regions,
    ): array {
        $page = [
            'template'   => $route,
            'layout'     => $layout,
            'page_type'  => $pageType,
            'layout_mod' => $layoutMod !== '' ? $layoutMod : $pageType,
            'regions'    => $regions,
        ];
        if (isset($regions['content']) && is_array($regions['content'])) {
            $page['blocks'] = $regions['content'];
        }

        return $this->finalizeScaffoldPage($route, $page);
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function finalizeScaffoldPage(string $route, array $page): array
    {
        $route = PageRegistry::normalizeRoute($route);
        if ($route === 'topic/detail') {
            $page['layout_mod']       = 'list';
            $extra                    = isset($page['extra_page_class']) ? trim((string) $page['extra_page_class']) : '';
            $page['extra_page_class'] = trim($extra . ' page-topic-detail');
        }

        return $page;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function emptyRegions(): array
    {
        $regions = [];
        foreach (PageRegistry::regionNames() as $name) {
            $regions[$name] = [];
        }

        return $regions;
    }

    /**
     * presets/_shared 或 preset 包内单页种子（site-clean 漫画/小说首页）。
     *
     * @return array<string, mixed>|null
     */
    private function pageFromRouteSeed(string $route, string $presetId): ?array
    {
        $seed = ThemePreset::readRouteSeed($route, $presetId);
        if ($seed === null || !isset($seed['regions']) || !is_array($seed['regions'])) {
            return null;
        }
        $regions = $seed['regions'];
        if (($regions['site_header'] ?? []) === []) {
            $regions['site_header'] = [$this->block('site_nav')];
        }
        if (($regions['footer'] ?? []) === []) {
            $regions['footer'] = $this->defaultFooterBlocks($presetId);
        } else {
            $regions['footer'] = PageBuilderFooterNormalizer::normalizeFooterBlocks(
                $regions['footer'],
                $this->footerNormalizeOpts($presetId),
            );
        }

        return $this->finalizePage(
            $route,
            (string) ($seed['page_type'] ?? 'list'),
            (string) ($seed['layout'] ?? 'base'),
            (string) ($seed['layout_mod'] ?? 'list'),
            $regions,
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function mangaIndexRegions(string $presetId): array
    {
        $regions                = $this->emptyRegions();
        $regions['site_header'] = [$this->block('site_nav')];
        $regions['footer']      = $this->defaultFooterBlocks($presetId);
        $regions['hero']        = [
            $this->block('manga_mosaic_hero', ['num' => 24, 'by' => 'hits_week']),
            $this->block('manga_genre_nav', ['num' => 16, 'more_url' => 'manga/show']),
        ];
        $regions['content'] = [
            $this->block('manga_home_spotlight', [
                'num'      => 7,
                'by'       => 'hits_month',
                'title'    => '为你推荐',
                'subtitle' => 'Pick你的最爱！',
            ]),
            $this->block('manga_home_row', [
                'by'       => 'hits_week',
                'num'      => 10,
                'title'    => '全网热议',
                'subtitle' => '恭喜你发现宝藏',
            ]),
            $this->block('manga_home_row', [
                'by'       => 'time',
                'num'      => 10,
                'title'    => '最近更新',
                'subtitle' => '追更不间断',
            ]),
            $this->block('manga_home_rank_tags', ['num' => 6, 'title' => '热门排行']),
        ];

        return $regions;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    /**
     * v10 `detailContentBlocks`：漫画/小说等专用详情块（非通用 grid + 侧栏榜）。
     *
     * @return list<array<string, mixed>>
     */
    private function detailContentBlocks(string $module): array
    {
        if ($module === 'art') {
            return [
                $this->block('art_detail', ['show_toc' => true, 'show_intro' => true]),
                $this->block('media_related_panel', [
                    'bind'       => 'art',
                    'layout'     => 'rows',
                    'num'        => 8,
                    'relation'   => true,
                    'context'    => 'detail',
                    'by'         => 'hits',
                    'title'      => '相关推荐',
                    'title_lang' => 'string_xgtj',
                    'card'       => 'poster-h',
                    'ratio'      => 'default',
                ]),
            ];
        }
        if ($module === 'topic') {
            return [
                $this->block('topic_detail', [
                    'show_intro'     => true,
                    'num'            => 0,
                    'vod_title'      => '专题影片',
                    'vod_title_lang' => 'topic_vod_title',
                    'art_title'      => '相关文章',
                    'art_title_lang' => 'string_topic_arts',
                ]),
                $this->block('theme_ads', ['slot' => 'all']),
            ];
        }
        if ($module === 'actor') {
            return [
                $this->block('actor_detail', ['show_intro' => true, 'num' => 12]),
            ];
        }
        if ($module === 'role') {
            return [
                $this->block('role_detail', ['show_intro' => true, 'num' => 8]),
            ];
        }
        if ($module === 'website') {
            return [
                $this->block('website_detail', ['show_intro' => true]),
            ];
        }
        if ($module === 'manga') {
            return [
                $this->block('manga_detail', [
                    'show_chapters' => true,
                    'show_intro'    => true,
                    'card'          => 'poster-v',
                    'ratio'         => '3-4',
                ]),
                $this->block('media_related_panel', [
                    'bind'       => 'manga',
                    'card'       => 'poster-v',
                    'num'        => 10,
                    'relation'   => true,
                    'context'    => 'detail',
                    'by'         => 'hits',
                    'title'      => '相关推荐',
                    'title_lang' => 'string_xgtj',
                    'layout'     => 'grid',
                    'ratio'      => 'default',
                ]),
            ];
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function playContentBlocks(string $module): array
    {
        if ($module === 'manga') {
            return [$this->block('manga_player', [])];
        }
        $blocks = [];
        if ($module === 'vod') {
            $blocks[] = $this->block('breadcrumb', ['auto' => true]);
        }
        $blocks[] = $this->block('vod_player', ['show_episodes' => true, 'show_nav' => false]);
        $blocks[] = $this->block('media_related_panel', [
            'num'        => 10,
            'context'    => 'play',
            'relation'   => false,
            'by'         => 'hits',
            'title'      => '相关推荐',
            'title_lang' => 'string_xgtj',
        ]);

        return $blocks;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function novelIndexRegionsFallback(string $presetId): array
    {
        $regions                = $this->emptyRegions();
        $regions['site_header'] = [$this->block('site_nav')];
        $regions['footer']      = $this->defaultFooterBlocks($presetId);
        $regions['hero']        = [
            $this->block('novel_genre_nav', ['num' => 16, 'more_url' => 'art/type']),
        ];
        $rankColumns = $this->block('columns', [
            'stack_at'  => 720,
            'col_left'  => 6,
            'col_right' => 6,
        ]);
        $rankColumns['slots'] = [
            [$this->block('novel_home_rank', ['top_index' => 1, 'num' => 10, 'section_id' => 'nv-rank-long'])],
            [$this->block('novel_home_rank', ['top_index' => 2, 'num' => 10, 'section_id' => 'nv-rank-short'])],
        ];
        $regions['content'] = [
            $rankColumns,
            $this->sectionWithBody('最新小说', [
                $this->block('art_list', [
                    'num'    => 30,
                    'by'     => 'time',
                    'order'  => 'desc',
                    'type'   => 0,
                    'render' => 'grid',
                    'card'   => 'poster-v',
                    'ratio'  => '3-4',
                ]),
            ], [
                'variant'   => 'card',
                'title_key' => 'art_index_latest_novel',
                'icon'      => 'book',
                'more_url'  => 'art/show',
            ]),
        ];

        return $regions;
    }

    /**
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function block(string $component, array $props = []): array
    {
        return [
            'component' => $component,
            'props'     => array_merge(PageBuilderKitScaffoldDefaults::for($component), $props),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultFooterBlocks(string $presetId): array
    {
        return PageBuilderFooterNormalizer::normalizeFooterBlocks(
            [$this->block('site_footer')],
            $this->footerNormalizeOpts($presetId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function footerNormalizeOpts(string $presetId): array
    {
        $scaffold = ThemePreset::scaffoldFlags($presetId);

        return !empty($scaffold['hide_pb_bottom_nav']) ? ['hide_bottom_nav' => true] : [];
    }

    /**
     * @param list<array<string, mixed>> $bodyBlocks
     * @param array<string, mixed>       $sectionProps
     *
     * @return array<string, mixed>
     */
    private function sectionWithBody(string $title, array $bodyBlocks, array $sectionProps = []): array
    {
        $props = array_merge(['title' => $title, 'variant' => 'plain'], $sectionProps);

        return [
            'component' => 'section',
            'props'     => $props,
            'slots'     => ['body' => $bodyBlocks],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sectionWithListBody(string $module, string $action, string $route, bool $paging = false): array
    {
        $listComp = $this->listComponentForModule($module);
        $props    = array_merge(PageBuilderKitScaffoldDefaults::for($listComp), [
            'num'    => 24,
            'render' => 'grid',
            'by'     => 'time',
            'type'   => 0,
        ]);
        if (in_array($module, ['vod', 'art', 'manga'], true) && in_array($action, ['type', 'show'], true)) {
            $props['type'] = 'current';
        } elseif ($listComp === 'content_feed') {
            $props['bind'] = $this->contentFeedBindForModule($module);
        }
        if ($paging) {
            $props['paging']  = true;
            $props['pageurl'] = $module . '/' . $action;
        }
        if ($module === 'vod' && $action === 'index') {
            $props['num']  = 48;
            $props['time'] = 'today';
            // 最近更新页 props.type=0（全部）：跨分类竖图用横槽 + runtime contain（同 vod/show 全部）
            $props['card']  = 'poster-h';
            $props['ratio'] = '16-9';
        }
        if ($module === 'vod' && $action === 'search') {
            // 全站关键词搜索常跨分类；勿按 mac_type_cover 逐条竖横混排
            $props['card']          = 'poster-h';
            $props['ratio']         = '16-9';
            $props['uniform_cover'] = true;
        }
        if ($module === 'actor' && $action === 'index') {
            $props['num'] = 48;
        }
        if ($module === 'manga') {
            $props['ratio'] = 'default';
        }
        if ($module === 'art') {
            $props['card']  = 'poster-v';
            $props['ratio'] = '3-4';
        }

        $sectionProps = ['variant' => 'plain', 'icon' => 'fire'];
        if ($module === 'art') {
            $sectionProps['icon'] = 'newspaper';
        } elseif ($module === 'manga') {
            $sectionProps['icon'] = 'book';
        } elseif ($module === 'topic') {
            $sectionProps['icon'] = 'collection';
        } elseif ($module === 'live') {
            $sectionProps['icon'] = 'broadcast';
        }

        if ($module === 'vod' && in_array($action, ['type', 'show'], true)) {
            $sectionProps['head_sort']  = 'vod_show';
            $sectionProps['sort_route'] = $action === 'type' ? 'type' : 'show';
            if ($action === 'type') {
                $sectionProps['show_more'] = false;
            }
        } elseif (in_array($module, ['art', 'manga'], true) && $action === 'show') {
            $sectionProps['head_sort'] = 'content_show';
        } elseif ($module === 'topic' && $action === 'index') {
            $sectionProps['show_more'] = false;
        } elseif ($module === 'actor' && $action === 'index') {
            $sectionProps['show_more'] = false;
            $sectionProps['title_key'] = 'string_actor_library';
        } elseif ($module === 'vod' && $action === 'index') {
            $sectionProps['head_sort']  = 'vod_index';
            $sectionProps['sort_route'] = 'index';
            $sectionProps['show_more']  = false;
            $sectionProps['title_key']  = 'string_zuijingx';
        } else {
            $sectionProps['more_url'] = $module . '/index';
        }
        if ($action === 'type') {
            $sectionProps['title_mode'] = 'type_name';
        } else {
            $titleLang = $this->listTitleLangForRoute($module, $action);
            if ($titleLang !== '') {
                $sectionProps['title_key'] = $titleLang;
            }
        }

        return $this->sectionWithBody('', [$this->block($listComp, $props)], $sectionProps);
    }

    private function listTitleLangForRoute(string $module, string $action): string
    {
        if ($action === 'search') {
            return 'string_search_results';
        }
        if ($action === 'type') {
            return 'string_type_content';
        }
        if ($action === 'show') {
            return 'string_filter_results';
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function sectionWithRank(): array
    {
        return $this->sectionWithBody(
            '本周排行',
            [$this->block('rank_list', ['num' => 5, 'period' => 'week'])],
            ['variant' => 'card', 'icon' => 'bar-chart'],
        );
    }

    private function listComponentForModule(string $module): string
    {
        $map = [
            'vod'     => 'vod_list',
            'art'     => 'art_list',
            'manga'   => 'manga_list',
            'website' => 'website_list',
            'topic'   => 'topic_list',
            'live'    => 'live_list',
            'actor'   => 'actor_list',
            'role'    => 'role_list',
        ];

        return $map[$module] ?? 'content_feed';
    }

    private function contentFeedBindForModule(string $module): string
    {
        $allowed = ['vod', 'art', 'manga', 'topic', 'live', 'website', 'actor', 'role', 'gbook'];

        return in_array($module, $allowed, true) ? $module : 'vod';
    }
}
