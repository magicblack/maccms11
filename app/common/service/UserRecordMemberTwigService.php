<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\template\v10compat\V10UrlBuilder;
use app\common\twig\PageBuilderMacPaging;
use app\common\util\ThemeDesignPreviewStubs;
use app\Request;
use think\facade\Db;

/**
 * 会员 PB 列表页（`plays_list` / `favs_list`）所需的 v10 形 Twig 变量：`list`、`param`、`__PAGING__`。
 */
final class UserRecordMemberTwigService
{
    public function __construct(
        private readonly LegacyApiSupport $legacyApi,
        private readonly V10UrlBuilder $urlBuilder,
    ) {
    }

    /**
     * @param array<string, mixed>           $data
     * @param array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int} $records
     *
     * @return array<string, mixed>
     */
    public function mergeListTwigVars(Request $request, array $data, array $records, string $route): array
    {
        $mid  = (int) $request->get('mid', 0);
        $list = $this->buildUlogList($records['items']);

        if ($list === [] && ThemeDesignPreviewStubs::active($request)) {
            $list = ThemeDesignPreviewStubs::memberUlogListPreview($route);
        }

        $pageUrl = $this->urlBuilder->model($route, [
            'mid'  => $mid > 0 ? $mid : null,
            'page' => PageBuilderMacPaging::PAGE_PLACEHOLDER,
        ]);

        $data['list']  = $list;
        $data['param'] = [
            'mid'   => $mid,
            'page'  => $records['page'],
            'limit' => $records['per_page'],
        ];
        $data['__PAGING__'] = PageBuilderMacPaging::pageParam(
            $records['total'],
            $records['per_page'],
            $records['page'],
            $pageUrl,
        );

        return $data;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function buildUlogList(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $vodIds   = [];
        $artIds   = [];
        $topicIds = [];
        $mangaIds = [];
        foreach ($items as $item) {
            $mid = (int) ($item['mid'] ?? 0);
            $rid = (int) ($item['rid'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            if ($mid === 1) {
                $vodIds[$rid] = $rid;
            } elseif ($mid === 2) {
                $artIds[$rid] = $rid;
            } elseif ($mid === 3) {
                $topicIds[$rid] = $rid;
            } elseif ($mid === 12) {
                $mangaIds[$rid] = $rid;
            }
        }

        $vods    = $this->loadVods(array_values($vodIds));
        $arts    = $this->loadArts(array_values($artIds));
        $topics  = $this->loadTopics(array_values($topicIds));
        $mangas  = $this->loadMangas(array_values($mangaIds));
        $episode = $this->loadEpisodeMeta($vods);

        $out = [];
        foreach ($items as $item) {
            $out[] = $this->toUlogRow($item, $vods, $arts, $topics, $mangas, $episode);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<int, array<string, mixed>> $vods
     * @param array<int, array<string, mixed>> $arts
     * @param array<int, array<string, mixed>> $topics
     * @param array<int, array<string, mixed>> $mangas
     * @param array<int, array{total: int, names: array<string, string>}> $episode 见 {@see self::loadEpisodeMeta()}
     *
     * @return array<string, mixed>
     */
    private function toUlogRow(array $item, array $vods, array $arts, array $topics, array $mangas, array $episode = []): array
    {
        $mid  = (int) ($item['mid'] ?? 0);
        $rid  = (int) ($item['rid'] ?? 0);
        $sid  = (int) ($item['sid'] ?? 0);
        $nid  = (int) ($item['nid'] ?? 0);
        $type = (int) ($item['type'] ?? 0);

        $position = (int) ($item['position'] ?? 0);
        $duration = (int) ($item['duration'] ?? 0);
        $ulogId   = (int) ($item['id'] ?? 0);

        $row = [
            'ulog_id'       => $ulogId,
            'ulog_mid'      => $mid,
            'ulog_type'     => $type,
            'ulog_rid'      => $rid,
            'ulog_sid'      => $sid,
            'ulog_nid'      => $nid,
            'ulog_point'    => $position,
            'ulog_duration' => $duration,
            'ulog_time'     => isset($item['created_at']) ? strtotime((string) $item['created_at']) : 0,
            'data'          => [],
            // ：模板早就有这个变量坑位（`plays_list` 第 57 行），此前无人填充；
            // 合并后只代表**当前这一集**的进度，不是整部剧的进度。
            'ulog_watch_progress' => $duration > 0 ? min(100, intdiv($position * 100, $duration)) : 0,
            'episode_watched'     => (int) ($item['episode_watched'] ?? 0),
            'episode'             => $this->episodeSlice($mid, $rid, $sid, $nid, $episode),
            'ulog_group_ids'      => $this->groupIds($item, $ulogId),
        ];

        if ($mid === 1 && isset($vods[$rid])) {
            $row['data'] = $this->vodData($vods[$rid], $sid, $nid, $type);
        } elseif ($mid === 2 && isset($arts[$rid])) {
            $row['data'] = $this->artData($arts[$rid], $nid, $type);
        } elseif ($mid === 3 && isset($topics[$rid])) {
            $row['data'] = $this->topicData($topics[$rid]);
        } elseif ($mid === 12 && isset($mangas[$rid])) {
            $row['data'] = $this->mangaData($mangas[$rid], $sid, $nid, $type);
        }

        return $row;
    }

    /**
     * 删除按钮要删的全部 `user_record.id`：按片合并的行带组内全部 id
     * （{@see \app\common\service\user\PlayHistoryMerge::paginate()}），其余列表只有本行。
     *
     * @param array<string, mixed> $item
     *
     * @return list<int>
     */
    private function groupIds(array $item, int $ulogId): array
    {
        if (!isset($item['group_ids']) || !is_array($item['group_ids']) || $item['group_ids'] === []) {
            return [$ulogId];
        }

        return array_values(array_map('intval', $item['group_ids']));
    }

    /**
     * ：行上的集数信息。
     *
     * - 视频（`mid=1`）：总集数 = `vod_play_url` 的 `MAX(nid)`，集名取当前集地址名，空则「第N集」；
     *   单集片（电影）不给名字——模板据此不显示「1/1 集」这种无信息量的徽标。
     * - 小说 / 漫画（`mid=2/12`）：总章节数不在这里查（章节表在播放页另行统计），只给当前章节号。
     *
     * 「看过 N 集」不在这里算：合并层已在行上写 `episode_watched`（{@see PlayHistoryMerge::paginate()}），
     * 模板优先用行字段，这里的 `watched` 只在没有合并信息时兜底为 0。
     *
     * @param array<int, array{total: int, names: array<string, string>}> $meta {@see self::loadEpisodeMeta()}
     *
     * @return array{nid: int, name: string, total: int, watched: int}
     */
    private function episodeSlice(int $mid, int $rid, int $sid, int $nid, array $meta): array
    {
        $empty = ['nid' => 0, 'name' => '', 'total' => 0, 'watched' => 0];
        if ($rid <= 0) {
            return $empty;
        }
        // 小说/漫画：只保留章节号，模板用「第N章/第N话」的表达，不走视频那套集名。
        if ($mid === 2 || $mid === 12) {
            return ['nid' => max(0, $nid), 'name' => '', 'total' => 0, 'watched' => 0];
        }
        if ($mid !== 1) {
            return $empty;
        }
        $item = $meta[$rid] ?? null;
        if ($item === null) {
            return $empty;
        }

        $total = $item['total'];
        // 「看过 N 集」由合并层统计（`PlayHistoryMerge::paginate()` 写回 `episode_watched`）；
        // 逐集列表（收藏页等）没有这一项，恒 0，模板只在 `/user/plays` 渲染。
        $watched = 0;

        if ($nid <= 0) {
            // 详情页的浏览/收藏式记录（sid/nid 为 0）没有「当前集」，不显示徽标。
            return ['nid' => 0, 'name' => '', 'total' => $total, 'watched' => $watched];
        }
        // 单集片（电影）：地址名多是「HD中字」这类版本标记，没有「第几集」的信息量，
        // 名字留空让模板整块不渲染（否则会显示「HD中字 · 已看 1/1 集」）。
        if ($total <= 1) {
            return ['nid' => $nid, 'name' => '', 'total' => $total, 'watched' => $watched];
        }
        $name = (string) ($item['names'][$sid . ':' . $nid] ?? '');

        return [
            'nid'     => $nid,
            'name'    => $name !== '' ? $name : '第' . $nid . '集',
            'total'   => $total,
            'watched' => $watched,
        ];
    }

    /**
     * ：一次查本页所有视频的**总集数**与**集名**（合并后每行的「当前集」），
     * 查询次数与行数无关。
     *
     * 总集数取 `MAX(nid)` 而不是 `COUNT(*)`：`vod_play_url` 每个播放源各有一份 url，
     * 多线路时 `COUNT(*)` 会成倍翻（与 `LegacyUlogApiService::continueRows()` 同口径）。
     * 集名按 `vod_id:sid:nid` 建索引，供 {@see self::episodeSlice()} 取当前集。
     *
     * @param array<int, array<string, mixed>> $vods
     *
     * @return array<int, array{total: int, names: array<string, string>}>
     */
    private function loadEpisodeMeta(array $vods): array
    {
        if ($vods === []) {
            return [];
        }
        $vodIds = array_values(array_unique(array_map(static fn (array $v): int => (int) ($v['id'] ?? 0), $vods)));
        $vodIds = array_values(array_filter($vodIds, static fn (int $id): bool => $id > 0));
        if ($vodIds === []) {
            return [];
        }

        $meta = [];
        foreach (Db::name('vod_play_url')->whereIn('vod_id', $vodIds)->field('vod_id,sid,nid,name')
            ->select()->toArray() as $url) {
            $vodId = (int) $url['vod_id'];
            $nid   = (int) $url['nid'];
            if (!isset($meta[$vodId])) {
                $meta[$vodId] = ['total' => 0, 'names' => []];
            }
            $sid  = (int) $url['sid'];
            $name = trim((string) $url['name']);
            if ($name !== '') {
                $meta[$vodId]['names'][$sid . ':' . $nid] = $name;
            }
            if ($nid > $meta[$vodId]['total']) {
                $meta[$vodId]['total'] = $nid;
            }
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $vod
     *
     * @return array<string, mixed>
     */
    private function vodData(array $vod, int $sid, int $nid, int $ulogType): array
    {
        $id     = (int) ($vod['id'] ?? 0);
        $en     = (string) ($vod['en'] ?? '');
        $typeId = (int) ($vod['type_id'] ?? 0);
        // v11 UrlRuleService 页型为 play/down（非 v10 路由名 vod_play/vod_down）
        $playPage = $ulogType === 5 ? 'down' : 'play';
        $link     = ($ulogType === 4 || $ulogType === 5) && $sid > 0 && $nid > 0
            ? $this->legacyApi->episodeLink($playPage, $id, $en, $typeId, $sid, $nid)
            : $this->legacyApi->contentLink('vod', $id, $en, $typeId);

        return [
            'id'   => $id,
            'name' => (string) ($vod['name'] ?? ''),
            'pic'  => $this->legacyApi->imageUrl((string) ($vod['pic'] ?? '')),
            'link' => $link,
            'type' => $this->typeSlice($typeId),
        ];
    }

    /**
     * @param array<string, mixed> $art
     *
     * @return array<string, mixed>
     */
    private function artData(array $art, int $nid, int $ulogType): array
    {
        $id     = (int) ($art['id'] ?? 0);
        $en     = (string) ($art['en'] ?? '');
        $typeId = (int) ($art['type_id'] ?? 0);
        $link   = $ulogType === 4 && $nid > 0
            ? $this->urlBuilder->model('art/read', ['id' => $id, 'page' => $nid])
            : $this->legacyApi->contentLink('art', $id, $en, $typeId);

        return [
            'id'   => $id,
            'name' => (string) ($art['name'] ?? ''),
            'pic'  => $this->legacyApi->imageUrl((string) ($art['pic'] ?? '')),
            'link' => $link,
            'type' => $this->typeSlice($typeId),
        ];
    }

    /**
     * @param array<string, mixed> $topic
     *
     * @return array<string, mixed>
     */
    private function topicData(array $topic): array
    {
        $id = (int) ($topic['id'] ?? 0);
        $en = (string) ($topic['en'] ?? '');

        return [
            'id'   => $id,
            'name' => (string) ($topic['name'] ?? ''),
            'pic'  => $this->legacyApi->imageUrl((string) ($topic['pic'] ?? '')),
            'link' => $this->legacyApi->contentLink('topic', $id, $en),
            'type' => ['type_id' => 0, 'type_name' => '', 'link' => ''],
        ];
    }

    /**
     * @param array<string, mixed> $manga
     *
     * @return array<string, mixed>
     */
    private function mangaData(array $manga, int $sid, int $nid, int $ulogType): array
    {
        $id     = (int) ($manga['id'] ?? 0);
        $en     = (string) ($manga['en'] ?? '');
        $typeId = (int) ($manga['type_id'] ?? 0);
        $link   = $ulogType === 4 && $sid > 0 && $nid > 0
            ? $this->legacyApi->episodeLink('manga_chapter', $id, $en, $typeId, $sid, $nid)
            : $this->legacyApi->contentLink('manga', $id, $en, $typeId);

        return [
            'id'   => $id,
            'name' => (string) ($manga['name'] ?? ''),
            'pic'  => $this->legacyApi->imageUrl((string) ($manga['pic'] ?? '')),
            'link' => $link,
            'type' => $this->typeSlice($typeId),
        ];
    }

    /**
     * @return array{type_id: int, type_name: string, link: string}
     */
    private function typeSlice(int $typeId): array
    {
        if ($typeId <= 0) {
            return ['type_id' => 0, 'type_name' => '', 'link' => ''];
        }
        $row = Db::name('type')->where('id', $typeId)->field('id,name,en')->find();

        return [
            'type_id'   => $typeId,
            'type_name' => is_array($row) ? (string) ($row['name'] ?? '') : '',
            'link'      => is_array($row)
                ? $this->legacyApi->typeLink(['id' => $typeId, 'en' => (string) ($row['en'] ?? '')])
                : '',
        ];
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadVods(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->indexRowsById(Db::name('vod')->whereIn('id', $ids)->field('id,name,pic,en,type_id')->select()->toArray());
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadArts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->indexRowsById(Db::name('art')->whereIn('id', $ids)->field('id,name,pic,en,type_id')->select()->toArray());
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadTopics(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->indexRowsById(
            Db::name('topic')->whereIn('id', $ids)->where('status', 1)->whereNull('recycled_at')
                ->field('id,name,pic,en')->select()->toArray(),
        );
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadMangas(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->indexRowsById(Db::name('manga')->whereIn('id', $ids)->field('id,name,pic,en,type_id')->select()->toArray());
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function indexRowsById(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $map[(int) ($row['id'] ?? 0)] = $row;
        }

        return $map;
    }
}
