<?php

declare(strict_types=1);

namespace plugin\lulutheme\controller;

use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyPlayList;
use app\common\service\plugin\lulutheme\LuluThemeText;
use app\common\service\VodPublicService;
use app\common\util\PlayUrlEncoder;
use app\Request;
use think\Response;

/**
 * 剧集列表 `/series` 与剧集详情 `/series/:id`（对照 k5u-mirror 06 / 30）。
 */
final class Series extends Base
{
    private const PER_PAGE = 24;

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->get('page', 1));
        $wd   = trim((string) $request->get('keyword', $request->get('wd', '')));
        if (mb_strlen($wd) > 100) {
            $wd = mb_substr($wd, 0, 100);
        }

        $query = [
            'page'     => $page,
            'per_page' => self::PER_PAGE,
            'order'    => 'time',
        ];
        if ($wd !== '') {
            $query['wd'] = $wd;
        }

        // 专页 series_type_id 优先；未配则回落首页剧集分区 sec_series_type_id
        $typeId = (int) $this->pluginConfig('series_type_id', 0);
        if ($typeId <= 0) {
            $typeId = (int) $this->pluginConfig('sec_series_type_id', 0);
        }
        if ($typeId > 0) {
            $query['type_id'] = $typeId;
        }

        $list  = $this->listVods($request, $query);
        $total = (int) $list['total'];
        $pages = max(1, (int) ceil($total / max(1, (int) $list['per_page'])));
        if ($page > $pages) {
            $page = $pages;
        }

        $items = [];
        foreach ($list['items'] as $it) {
            $items[] = $this->mapSeriesCard($it);
        }

        return $this->render('series/index', [
            'hide_tabbar'    => true,
            'show_topnav'    => false,
            'series_items'   => $items,
            'series_total'   => $total,
            'series_page'    => (int) $list['page'],
            'series_pages'   => $pages,
            'series_per'     => (int) $list['per_page'],
            'series_keyword' => $wd,
            'series_type_id' => $typeId,
        ]);
    }

    public function show(Request $request, string $id = ''): Response
    {
        $id = (string) $request->param('id', $id);
        if ($id === '' || !ctype_digit($id)) {
            return $this->renderMissing();
        }

        $vodId = (int) $id;
        $vod   = $this->detailVod($request, $vodId);
        if ($vod === null) {
            return $this->renderMissing();
        }

        $sources = is_array($vod['play_sources'] ?? null) ? $vod['play_sources'] : [];
        $source  = $sources[0] ?? null;
        $urls    = is_array($source) && is_array($source['urls'] ?? null) ? array_values($source['urls']) : [];
        $sid     = (int) (is_array($source) ? ($source['sid'] ?? 1) : 1);

        $epParam = $request->get('ep', $request->get('nid', ''));
        $nid     = ctype_digit((string) $epParam) ? (int) $epParam : 0;
        if ($nid <= 0 && $urls !== []) {
            $nid = (int) ($urls[0]['nid'] ?? 1);
        }
        if ($nid <= 0) {
            $nid = 1;
        }

        $episodes = [];
        $curIndex = 0;
        foreach ($urls as $i => $u) {
            $enid       = (int) ($u['nid'] ?? ($i + 1));
            $name       = (string) ($u['name'] ?? str_replace('{n}', (string) $enid, LuluThemeText::t('ui_episode_n', $this->activeLang())));
            $episodes[] = [
                'nid'   => $enid,
                'name'  => $name,
                'title' => $name,
                'href'  => '/series/' . $vodId . '?ep=' . $enid,
                'url'   => (string) ($u['url'] ?? ''),
            ];
            if ($enid === $nid) {
                $curIndex = $i;
            }
        }

        $current = $episodes[$curIndex] ?? null;
        if ($current === null && $episodes !== []) {
            $current  = $episodes[0];
            $nid      = (int) $current['nid'];
            $curIndex = 0;
        }

        $prev = $curIndex > 0 ? $episodes[$curIndex - 1] : null;
        $next = isset($episodes[$curIndex + 1]) ? $episodes[$curIndex + 1] : null;

        $updated = count($episodes);
        $totalEp = (int) ($vod['total'] ?? 0);
        if ($totalEp <= 0) {
            $totalEp = $updated;
        }
        $isEnd = (int) ($vod['is_end'] ?? 0) === 1;

        $playerAaaa   = $this->buildPlayerAaaa($request, $vodId, $sid, $nid, $vod, is_array($source) ? $source : [], $current);
        $playerConfig = [];
        try {
            /** @var LegacyPlayList $legacy */
            $legacy       = app(LegacyPlayList::class);
            $playerConfig = $legacy->macPlayerConfig();
        } catch (\Throwable $e) {
            $playerConfig = [];
        }

        $blurb = trim((string) ($vod['blurb'] ?? ''));
        if ($blurb === '') {
            $blurb = trim((string) ($vod['content'] ?? ''));
        }

        return $this->render('series/show', [
            'hide_tabbar'     => true,
            'show_topnav'     => false,
            'vod'             => $vod,
            'series_id'       => $vodId,
            'series_title'    => (string) ($vod['name'] ?? ''),
            'series_blurb'    => $blurb,
            'series_updated'  => $updated,
            'series_total_ep' => $totalEp,
            'series_is_end'   => $isEnd,
            'series_episodes' => $episodes,
            'series_current'  => $current,
            'series_prev'     => $prev,
            'series_next'     => $next,
            'series_nid'      => $nid,
            'series_sid'      => $sid,
            'player_aaaa'     => $playerAaaa,
            'player_config'   => $playerConfig,
            'play_sources'    => $sources,
        ]);
    }

    private function renderMissing(): Response
    {
        return $this->render('series/show', [
            'hide_tabbar'     => true,
            'show_topnav'     => false,
            'vod'             => [],
            'series_id'       => 0,
            'series_title'    => '',
            'series_blurb'    => '',
            'series_updated'  => 0,
            'series_total_ep' => 0,
            'series_is_end'   => false,
            'series_episodes' => [],
            'series_current'  => null,
            'series_prev'     => null,
            'series_next'     => null,
            'series_nid'      => 0,
            'series_sid'      => 1,
            'player_aaaa'     => [],
            'player_config'   => [],
            'play_sources'    => [],
            'series_missing'  => true,
        ]);
    }

    /**
     * @param array<string, mixed> $it
     *
     * @return array<string, mixed>
     */
    private function mapSeriesCard(array $it): array
    {
        $id   = (int) ($it['id'] ?? 0);
        $name = (string) ($it['name'] ?? '');
        $pic  = (string) ($it['pic'] ?? '');
        if ($pic === '') {
            $pic = (string) ($it['pic_thumb'] ?? '');
        }
        $remarks = trim((string) ($it['remarks'] ?? ''));
        $isEnd   = (int) ($it['is_end'] ?? 0) === 1;

        $lang     = $this->activeLang();
        $ended    = LuluThemeText::t('ui_series_ended', $lang);
        $updating = LuluThemeText::t('ui_series_updating', $lang);
        $badge    = $isEnd ? $ended : ($remarks !== '' ? $remarks : $updating);
        // 角标优先完结态；remarks 已是「完结」类文案时仍显示已完结
        if (!$isEnd && (str_contains($remarks, '完结') || str_contains($remarks, '全') || str_contains($remarks, '完結'))) {
            $badge = $ended;
            $isEnd = true;
        }

        $tag = $this->formatUpdateTag($remarks, $isEnd, $lang);

        return [
            'id'     => $id,
            'title'  => $name,
            'name'   => $name,
            'pic'    => $pic,
            'badge'  => $badge,
            'tag'    => $tag,
            'is_end' => $isEnd,
            'href'   => $id > 0 ? '/series/' . $id : '#',
        ];
    }

    private function formatUpdateTag(string $remarks, bool $isEnd, string $lang): string
    {
        $tpl = LuluThemeText::t('ui_updated_mn', $lang);
        if ($remarks !== '') {
            // 已是「已更新 x / y 集」或含集数信息则直接用
            if (preg_match('/已更新\s*\d+\s*\/\s*\d+/u', $remarks)) {
                return $remarks;
            }
            if (preg_match('/(\d+)\s*\/\s*(\d+)/', $remarks, $m)) {
                return str_replace(['{m}', '{n}'], [$m[1], $m[2]], $tpl);
            }
            if (preg_match('/更新.*?(\d+)/u', $remarks, $m)) {
                $n = $m[1];

                return str_replace(['{m}', '{n}'], [$n, $n], $tpl);
            }
            if (preg_match('/(\d+)\s*集/u', $remarks, $m)) {
                $n = $m[1];

                return str_replace(['{m}', '{n}'], [$n, $n], $tpl);
            }
        }

        return $isEnd
            ? LuluThemeText::t('ui_series_ended', $lang)
            : LuluThemeText::t('ui_series_ongoing', $lang);
    }

    /**
     * @param array<string, mixed>      $vod
     * @param array<string, mixed>      $source
     * @param array<string, mixed>|null $current
     *
     * @return array<string, mixed>
     */
    private function buildPlayerAaaa(Request $request, int $id, int $sid, int $nid, array $vod, array $source, ?array $current): array
    {
        $encrypt = 0;
        try {
            /** @var ConfigService $cfg */
            $cfg     = app(ConfigService::class);
            $encrypt = (int) ($cfg->get('legacy')['encrypt'] ?? 0);
        } catch (\Throwable $e) {
            $encrypt = 0;
        }

        $url = is_array($current) ? (string) ($current['url'] ?? '') : '';
        // 优先走 webPlayPage，拿 gate 后的真实可播地址
        try {
            /** @var VodPublicService $vods */
            $vods = app(VodPublicService::class);
            $page = $vods->webPlayPage($id, $sid, $nid, $this->activeLang(), $this->identity($request));
            if (is_array($page)) {
                $gate = is_array($page['gate'] ?? null) ? $page['gate'] : [];
                $ok   = (($gate['state'] ?? '') === VodPublicService::PAGE_OK);
                $ep   = is_array($page['episode'] ?? null) ? $page['episode'] : [];
                if ($ok) {
                    $url = (string) ($ep['url'] ?? $url);
                } else {
                    $url = '';
                }
                if (is_array($page['source'] ?? null) && $source === []) {
                    $source = $page['source'];
                }
            }
        } catch (\Throwable $e) {
            // 保留 detail 里的 url
        }

        return [
            'flag'      => 'play',
            'encrypt'   => $encrypt,
            'trysee'    => (int) ($vod['trysee_minutes'] ?? 0),
            'points'    => (int) (($vod['purchase']['play']['points'] ?? 0)),
            'link'      => '/series/' . $id . '?ep={nid}',
            'link_next' => '',
            'link_pre'  => '',
            'url'       => $url !== '' ? PlayUrlEncoder::encode($url, $encrypt) : '',
            'url_next'  => '',
            'from'      => (string) ($source['flag'] ?? ''),
            'server'    => (string) ($source['server'] ?? ''),
            'note'      => (string) ($source['note'] ?? ''),
            'id'        => $id,
            'sid'       => $sid,
            'nid'       => $nid,
            'vod_data'  => [
                'vod_name'     => (string) ($vod['name'] ?? ''),
                'vod_actor'    => (string) ($vod['actor'] ?? ''),
                'vod_director' => (string) ($vod['director'] ?? ''),
                'vod_class'    => '',
            ],
        ];
    }
}
