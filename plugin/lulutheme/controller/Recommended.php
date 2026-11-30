<?php

declare(strict_types=1);

namespace plugin\lulutheme\controller;

use app\common\service\plugin\lulutheme\LuluThemeText;
use app\Request;
use think\Response;

/**
 * 高分推荐专页（对照 k5u-mirror/pages-static/05-recommended.html）。
 * 源站路由 /recommended；按 score 降序分页，每页 20 条。
 */
final class Recommended extends Base
{
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $page  = max(1, (int) $request->get('page', 1));
        $query = [
            'order'    => 'score',
            'sort'     => 'desc',
            'page'     => $page,
            'per_page' => self::PER_PAGE,
        ];
        // 与首页高分推荐同源：sec_movie_type_id
        $movieTid = (int) $this->pluginConfig('sec_movie_type_id', 0);
        if ($movieTid > 0) {
            $query['type_id'] = $movieTid;
        }
        $bag = $this->listVods($request, $query);

        $typeNames = $this->typeNameMap();
        $items     = [];
        foreach ($bag['items'] as $it) {
            $tid  = (int) ($it['type_id'] ?? 0);
            $area = trim((string) ($it['area'] ?? ''));
            $year = (int) ($it['year'] ?? 0);
            $tags = [];
            if ($area !== '') {
                $tags[] = $area;
            }
            if ($year > 0) {
                $tags[] = (string) $year;
            }
            $items[] = array_merge($it, [
                'type_name' => $typeNames[$tid] ?? ($typeNames[(int) ($it['type_id_1'] ?? 0)] ?? ''),
                'tags'      => $tags,
            ]);
        }

        $totalPages = max(1, (int) ceil($bag['total'] / self::PER_PAGE));

        return $this->render('label/recommended', [
            'page_title' => LuluThemeText::t('ui_recommended_title', $this->activeLang()),
            'items'      => $items,
            'pagination' => [
                'page'        => $bag['page'],
                'per_page'    => $bag['per_page'],
                'total'       => $bag['total'],
                'total_pages' => $totalPages,
            ],
            'page_base' => '/recommended',
        ]);
    }
}
