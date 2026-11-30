<?php

declare(strict_types=1);

namespace app\common\util;

use app\Request;

/**
 * 主题设计器预览：本地无内容库或记录已删时，仍渲染 PB 详情/播放壳，避免 iframe 落到 ThinkPHP 404。
 */
final class ThemeDesignPreviewStubs
{
    public static function active(Request $request): bool
    {
        return $request->themeDesignPreview !== null && $request->themeDesignPreview !== '';
    }

    /**
     * 分类列表预览：分类停用/缺失时仍渲染 PB type/index 壳。
     *
     * @return array{type: array<string, mixed>, children: array<int, mixed>, parent: null, items: array<int, mixed>, pagination: array<string, mixed>}
     */
    public static function typePage(string $en, int $mid = 1): array
    {
        return [
            'type' => [
                'id'            => 0,
                'en'            => $en !== '' ? $en : 'preview-type',
                'sort'          => 0,
                'mid'           => $mid,
                'pid'           => 0,
                'name'          => '预览分类',
                'name_fallback' => false,
                'status'        => 1,
                'type_id'       => 0,
                'type_name'     => '预览分类',
                'type_en'       => $en !== '' ? $en : 'preview-type',
            ],
            'children'   => [],
            'parent'     => null,
            'items'      => [],
            'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
        ];
    }

    /**
     * @return array{manga: array<string, mixed>, type: array<string, mixed>}
     */
    public static function mangaPage(int $id): array
    {
        return [
            'manga' => self::mangaRow($id),
            'type'  => [
                'id'        => 0,
                'type_id'   => 0,
                'type_name' => '漫画',
                'type_en'   => 'manga',
                'mid'       => 12,
            ],
        ];
    }

    /**
     * @return array{manga: array<string, mixed>, type: array<string, mixed>, chapter: array<string, mixed>}
     */
    public static function mangaChapterPage(int $id, int $sid, int $nid): array
    {
        $base = self::mangaPage($id);

        return [
            'manga'   => $base['manga'],
            'type'    => $base['type'],
            'chapter' => [
                'sid'         => $sid,
                'nid'         => $nid,
                'source_name' => '默认',
                'name'        => '预览章节',
                'url'         => '',
                'pages'       => [],
                'restricted'  => false,
                'prev'        => null,
                'next'        => null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mangaRow(int $id): array
    {
        $sid = 1;
        $nid = 1;

        return [
            'id'              => $id,
            'manga_id'        => $id,
            'manga_name'      => '预览漫画',
            'name'            => '预览漫画',
            'manga_sub'       => '',
            'manga_pic'       => '',
            'manga_remarks'   => '主题设计预览',
            'manga_blurb'     => '本地暂无漫画数据，仅用于搭建器预览版式。',
            'manga_content'   => '<p>主题设计预览占位正文。</p>',
            'manga_hits'      => 0,
            'manga_score'     => '0.0',
            'en'              => 'preview-manga',
            'type_id'         => 0,
            'manga_page_list' => [
                $sid => [
                    'urls' => [
                        $nid => [
                            'name' => '预览章节',
                            'url'  => '',
                        ],
                    ],
                    'url_count' => 1,
                ],
            ],
        ];
    }

    /**
     * @return array{vod: array<string, mixed>, type: array<string, mixed>}
     */
    public static function vodPage(int $id): array
    {
        // 默认中性桩，避免非 lulu 主题预览被写死成 lulu 素材/黑料标签
        $base = [
            'vod' => [
                'id'          => $id,
                'vod_id'      => $id,
                'vod_name'    => '预览视频',
                'name'        => '预览视频',
                'vod_pic'     => '',
                'vod_blurb'   => '主题设计预览占位。',
                'vod_remarks' => '预览',
                'en'          => 'preview-vod',
                'type_id'     => 0,
            ],
            'type' => ['id' => 0, 'type_id' => 0, 'type_name' => '视频', 'mid' => 1],
        ];

        $pack = '';
        try {
            $req  = request();
            $pack = is_string($req->activeTemplatePack ?? null) ? (string) $req->activeTemplatePack : '';
        } catch (\Throwable) {
            $pack = '';
        }
        if ($pack !== 'lulu') {
            return $base;
        }

        $poster      = '/theme/lulu/asset/images/placeholder/poster-1.svg';
        $base['vod'] = array_merge($base['vod'], [
            'name'      => '预览视频 · 详情页验收',
            'pic'       => $poster,
            'vod_pic'   => $poster,
            'pic_thumb' => $poster,
            'blurb'     => '主题设计预览占位。标签、立即播放、广告位与相关推荐均需在截图可见。',
            'content'   => '<p>主题设计预览正文。用于核对视频详情页布局与广告位回落几何。</p>'
                . '<p><img src="/theme/lulu/asset/images/placeholder/poster-2.svg" alt=""></p>'
                . '<p><img src="/theme/lulu/asset/images/placeholder/poster-3.svg" alt=""></p>'
                . '<p><img src="/theme/lulu/asset/images/placeholder/poster-4.svg" alt=""></p>',
            'remarks'      => '预览',
            'type_name'    => '预览分类',
            'class'        => '预览,验收',
            'tag'          => '预览,验收',
            'tags'         => ['预览', '验收'],
            'director'     => '预览作者',
            'year'         => 2026,
            'area'         => '预览',
            'play_sources' => [
                [
                    'sid'  => 1,
                    'name' => '默认',
                    'urls' => [['nid' => 1, 'name' => '正片']],
                ],
            ],
        ]);
        $base['type'] = [
            'id'        => 0,
            'type_id'   => 0,
            'name'      => '预览分类',
            'type_name' => '预览分类',
            'en'        => 'preview-type',
            'type_en'   => 'preview-type',
            'mid'       => 1,
        ];

        return $base;
    }

    /**
     * @return array{art: array<string, mixed>, type: array<string, mixed>}
     */
    public static function artPage(int $id): array
    {
        return [
            'art' => [
                'id'            => $id,
                'art_id'        => $id,
                'art_name'      => '预览文章',
                'name'          => '预览文章',
                'art_pic'       => '',
                'art_blurb'     => '主题设计预览占位。',
                'art_content'   => '<p>预览正文</p>',
                'en'            => 'preview-art',
                'type_id'       => 0,
                'art_page_list' => [
                    1 => ['page' => 1, 'title' => '预览章节'],
                ],
            ],
            'type' => ['id' => 0, 'type_id' => 0, 'type_name' => '文章', 'mid' => 2],
        ];
    }

    /**
     * @return array{art: array<string, mixed>, type: array<string, mixed>, read_page: array<string, mixed>}
     */
    public static function artReadPage(int $id, int $page): array
    {
        $base = self::artPage($id);

        return array_merge($base, [
            'read_page' => [
                'page'       => $page,
                'page_count' => 1,
                'title'      => '预览章节',
                'content'    => '<p>主题设计预览占位正文。</p>',
                'restricted' => false,
                'prev'       => null,
                'next'       => null,
            ],
        ]);
    }

    /**
     * @return array{actor: array<string, mixed>}
     */
    public static function actorPage(int $id): array
    {
        return [
            'actor' => [
                'id'          => $id,
                'actor_id'    => $id,
                'actor_name'  => '预览演员',
                'name'        => '预览演员',
                'actor_pic'   => '',
                'actor_blurb' => '主题设计预览占位。',
                'en'          => 'preview-actor',
                'type_id'     => 0,
            ],
        ];
    }

    /**
     * @return array{website: array<string, mixed>}
     */
    public static function websitePage(int $id): array
    {
        return [
            'website' => [
                'id'            => $id,
                'website_id'    => $id,
                'website_name'  => '预览网址',
                'name'          => '预览网址',
                'website_pic'   => '',
                'website_blurb' => '主题设计预览占位。',
                'en'            => 'preview-website',
                'type_id'       => 0,
            ],
        ];
    }

    /**
     * @return array{topic: array<string, mixed>}
     */
    /**
     * @return array{topic: array<string, mixed>, related: array{items: array<int, mixed>, pagination: array<string, mixed>}}
     */
    public static function topicDetailPage(int $id): array
    {
        return [
            'topic' => [
                'id'          => $id,
                'topic_id'    => $id,
                'topic_name'  => '预览专题',
                'name'        => '预览专题',
                'topic_pic'   => '',
                'topic_blurb' => '主题设计预览占位。',
                'en'          => 'preview-topic',
            ],
            'related' => [
                'items'      => [],
                'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
            ],
        ];
    }

    /**
     * 会员列表 PB 预览：无真实 user_record 时仍展示一行样例（对齐 site-clean 壳层）。
     *
     * @return list<array<string, mixed>>
     */
    public static function memberUlogListPreview(string $route): array
    {
        if ($route === 'user/favs') {
            return [
                [
                    'ulog_id'       => 900001,
                    'ulog_mid'      => 1,
                    'ulog_type'     => 2,
                    'ulog_rid'      => 1,
                    'ulog_sid'      => 0,
                    'ulog_nid'      => 0,
                    'ulog_point'    => 0,
                    'ulog_duration' => 0,
                    'ulog_time'     => time(),
                    'data'          => [
                        'id'   => 1,
                        'name' => '预览收藏视频',
                        'pic'  => '',
                        'link' => '/vod/1.html',
                        'type' => ['type_id' => 0, 'type_name' => '视频', 'link' => ''],
                    ],
                ],
            ];
        }

        if ($route !== 'user/plays') {
            return [];
        }

        return [
            [
                'ulog_id'       => 900002,
                'ulog_mid'      => 1,
                'ulog_type'     => 4,
                'ulog_rid'      => 1,
                'ulog_sid'      => 1,
                'ulog_nid'      => 1,
                'ulog_point'    => 120,
                'ulog_duration' => 3600,
                'ulog_time'     => time(),
                'data'          => [
                    'id'   => 1,
                    'name' => '预览播放记录',
                    'pic'  => '',
                    'link' => '/play/1/1/1.html',
                    'type' => ['type_id' => 0, 'type_name' => '视频', 'link' => ''],
                ],
            ],
        ];
    }
}
