<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\exception\ApiException;
use app\common\service\plugin\kanjutheme\PlaylistService;
use app\common\service\UserAuthService;
use app\Request;
use think\Response;

/**
 * 片单 4 页：接 PlaylistService 真数据（不再用分类切片冒充）。
 */
final class Playlist extends Base
{
    private const LIMIT = 20;

    public function mine(Request $request): Response
    {
        $user      = app()->make(UserAuthService::class)->resolvePageUser($request);
        $loggedIn  = $user !== null;
        $created   = [];
        $collected = [];
        $favCount  = 0;

        if ($loggedIn) {
            /** @var PlaylistService $svc */
            $svc  = app(PlaylistService::class);
            $list = $svc->listMine((int) $user->id, 'movies');
            foreach ($list as $pl) {
                if (!empty($pl['is_system'])) {
                    $favCount = (int) ($pl['item_count'] ?? 0);
                    continue;
                }
                $created[] = $this->dtoToCard($pl);
            }
            foreach ($svc->listFavorited((int) $user->id, 'movies') as $pl) {
                // 副标「我收藏的」由 mine.twig 按当前语言（pl_saved）渲染，这里不写死文案
                $card        = $this->dtoToCard($pl);
                $card['sub'] = '';
                $collected[] = $card;
            }
        }

        $createdMidnight = [];
        if ($loggedIn) {
            /** @var PlaylistService $svc */
            $svc = app(PlaylistService::class);
            foreach ($svc->listMine((int) $user->id, 'midnight') as $pl) {
                $createdMidnight[] = $this->dtoToCard($pl);
            }
        }

        return $this->render('playlists/mine', [
            'pl_logged_in'        => $loggedIn,
            'pl_created'          => $created,
            'pl_created_midnight' => $createdMidnight,
            'pl_collected'        => $collected,
            'pl_limit'            => self::LIMIT,
            'pl_favorites_count'  => $favCount,
            'pl_data_note'        => 'playlist-service',
        ]);
    }

    public function explore(Request $request): Response
    {
        $sort = strtolower((string) $request->get('sort', 'hot'));
        if ($sort !== 'new') {
            $sort = 'hot';
        }

        /** @var PlaylistService $svc */
        $svc      = app(PlaylistService::class);
        $hot      = $svc->explore('hot', 1, 40);
        $new      = $svc->explore('new', 1, 40);
        $itemsHot = array_map(fn (array $p): array => $this->dtoToCard($p, '热门'), $hot['items']);
        $itemsNew = array_map(fn (array $p): array => $this->dtoToCard($p, '最新'), $new['items']);

        return $this->render('playlists/explore', [
            'items'        => $sort === 'new' ? $itemsNew : $itemsHot,
            'items_hot'    => $itemsHot,
            'items_new'    => $itemsNew,
            'pl_sort'      => $sort,
            'pl_data_note' => 'playlist-service',
        ]);
    }

    public function shareCode(Request $request): Response
    {
        return $this->render('playlists/share_code', ['items' => []]);
    }

    public function show(Request $request, string $id = ''): Response
    {
        $id = (string) $request->param('id', $id);
        if ($id === '' || $id === 'none' || !ctype_digit($id)) {
            return $this->render('playlists/detail', [
                'playlist_id'   => $id,
                'playlist_name' => '',
                'items'         => [],
            ]);
        }

        $viewer = null;
        $user   = app()->make(UserAuthService::class)->resolvePageUser($request);
        if ($user !== null) {
            $viewer = (int) $user->id;
        }

        try {
            /** @var PlaylistService $svc */
            $svc  = app(PlaylistService::class);
            $data = $svc->detail((int) $id, $viewer);
        } catch (ApiException $e) {
            return $this->render('playlists/detail', [
                'playlist_id'   => $id,
                'playlist_name' => '',
                'items'         => [],
            ]);
        }

        $items = [];
        foreach ($data['items'] ?? [] as $it) {
            $vodId = (int) ($it['vod_id'] ?? 0);
            $vod   = is_array($it['vod'] ?? null) ? $it['vod'] : [];
            $name  = (string) ($vod['name'] ?? ('#' . $vodId));
            $pic   = (string) ($vod['pic'] ?? '');
            $meta  = trim((string) ($vod['remarks'] ?? ''));
            if ($meta === '' && !empty($vod['year'])) {
                $meta = (string) $vod['year'];
            }
            $items[] = [
                'id'    => $vodId,
                'title' => $name,
                'name'  => $name,
                'pic'   => $pic,
                'meta'  => $meta,
                'href'  => $vodId > 0 ? '/play/' . $vodId . '/1/1.html' : '#',
            ];
        }

        return $this->render('playlists/detail', [
            'playlist_id'        => (string) ($data['id'] ?? $id),
            'playlist_name'      => (string) ($data['title'] ?? ''),
            'playlist_author'    => !empty($data['is_system']) ? '系统' : '用户片单',
            'playlist_is_owner'  => $viewer !== null && (int) ($data['user_id'] ?? 0) === $viewer,
            'playlist_is_saved'  => !empty($data['is_saved']),
            'playlist_is_system' => !empty($data['is_system']),
            'playlist_count'     => (int) ($data['item_count'] ?? count($items)),
            'playlist_favs'      => (int) ($data['fav_count'] ?? 0),
            'playlist_likes'     => 0,
            'items'              => $items,
        ]);
    }

    /**
     * @param array<string, mixed> $pl
     *
     * @return array<string, mixed>
     */
    private function dtoToCard(array $pl, string $subOverride = ''): array
    {
        $cover = (string) ($pl['cover'] ?? '');
        $sub   = $subOverride !== '' ? $subOverride : ((int) ($pl['visibility'] ?? 0) === 1 ? '公开' : '私密');

        return [
            'id'     => (string) ($pl['id'] ?? ''),
            'title'  => (string) ($pl['title'] ?? ''),
            'sub'    => $sub,
            'num'    => (int) ($pl['item_count'] ?? 0),
            'pic'    => $cover,
            'poster' => $cover,
        ];
    }
}
