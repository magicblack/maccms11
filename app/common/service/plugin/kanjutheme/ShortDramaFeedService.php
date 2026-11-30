<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\Request;
use think\facade\Db;

/**
 * 竖屏短剧 feed：配置分类 → 名称启发式 → 关键词/全站最新（降级）。
 */
final class ShortDramaFeedService
{
    private const DEFAULT_LIMIT = 12;

    public function __construct(
        private readonly KanjuThemeConfig $themeConfig,
        private readonly VodPublicService $vods,
        private readonly TypeService $types,
        private readonly ConfigService $config,
        private readonly UserAuthService $userAuth,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string, pool_refreshed_at: string, source: string}
     */
    public function feed(Request $request, int $limit = self::DEFAULT_LIMIT, string $cursor = ''): array
    {
        $limit    = max(1, min(50, $limit));
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        // ：配置的短剧分类当前访客没有列表权限时跳过这个池（落到关键词 / 全站最新），不让整个 feed 403。
        $plan = array_values(array_filter(
            $this->poolPlan($lang),
            fn (array $pool): bool => !isset($pool['query']['type_id']) || $this->vods->canListType((int) $pool['query']['type_id'], $identity),
        ));
        $state = $this->decodeCursor($cursor) ?? ['pool' => 0, 'page' => 1, 'order' => 'hits', 'seen' => []];
        $seen  = $this->normalizeSeenIds($state['seen'] ?? []);

        $poolIndex = max(0, min(count($plan) - 1, (int) ($state['pool'] ?? 0)));
        $page      = max(1, (int) ($state['page'] ?? 1));
        $order     = ($state['order'] ?? 'hits') === 'time' ? 'time' : 'hits';

        $rawItems       = [];
        $total          = 0;
        $perPage        = $limit;
        $usedPool       = $plan[$poolIndex];
        $usedOrder      = $order;
        $lastBatchCount = 0;

        while ($poolIndex < count($plan) && count($rawItems) < $limit) {
            $usedPool       = $plan[$poolIndex];
            $query          = $usedPool['query'] + ['per_page' => $perPage, 'page' => $page, 'order' => $usedOrder];
            $result         = $this->vods->list($query, $lang, $identity);
            $batch          = $result['items'];
            $lastBatchCount = count($batch);
            $total          = $result['total'];
            foreach ($batch as $row) {
                if (count($rawItems) >= $limit) {
                    break;
                }
                $vid = (int) ($row['id'] ?? 0);
                if ($vid > 0 && isset($seen[$vid])) {
                    continue;
                }
                $rawItems[] = $row;
                if ($vid > 0) {
                    $seen[$vid] = true;
                }
            }
            if (count($rawItems) >= $limit) {
                break;
            }
            if ($lastBatchCount > 0 && $page * $perPage < $total) {
                ++$page;
                continue;
            }
            ++$poolIndex;
            $page      = 1;
            $usedOrder = $poolIndex >= count($plan) - 1 ? 'time' : 'hits';
        }

        $rawItems = $this->prioritizePoster($rawItems);
        $cards    = $this->mapFeedItems($rawItems);
        $cards    = $this->attachCommentCounts($cards);

        $canPage     = $lastBatchCount > 0 && $page * $perPage < $total;
        $canNextPool = $poolIndex + 1                          < count($plan);
        $nextCursor  = $this->buildNextCursor(
            $poolIndex,
            $page,
            $usedOrder,
            $canPage,
            $canNextPool,
            count($rawItems),
            $perPage,
            count($plan),
            array_keys($seen),
        );

        return [
            'items'             => $cards,
            'next_cursor'       => $nextCursor,
            'pool_refreshed_at' => date('c'),
            'source'            => $usedPool['source'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function feedItemsForSsr(Request $request, int $limit = self::DEFAULT_LIMIT): array
    {
        return $this->feed($request, $limit, '')['items'];
    }

    /**
     * 沉浸页直链 `/short-drama/{vod_id}`：不在当前 feed 窗口时仍渲染该片（置顶一条）。
     *
     * @return array<string, mixed>|null
     */
    public function cardForVod(Request $request, int $vodId): ?array
    {
        if ($vodId <= 0) {
            return null;
        }
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        try {
            $vod = $this->vods->detail($vodId, $lang, $identity);
        } catch (ApiException) {
            return null;
        }

        $cards = $this->mapFeedItems([$vod]);

        return $this->attachCommentCounts($cards)[0] ?? null;
    }

    /**
     * @return list<array{source: string, query: array<string, mixed>}>
     */
    private function poolPlan(string $lang): array
    {
        $tid = $this->themeConfig->resolvedTypeId('short_drama');
        if ($tid > 0) {
            return [
                ['source' => 'type_id:' . $tid, 'query' => ['type_id' => $tid]],
                ['source' => 'fallback:recent', 'query' => []],
            ];
        }

        $tids      = $this->vodRootTids($lang);
        $preferTid = $tids['短剧'] ?? $tids['连续剧'] ?? $tids['国产剧'] ?? 0;
        if ($preferTid > 0) {
            return [
                ['source' => 'heuristic_type:' . $preferTid, 'query' => ['tid' => $preferTid]],
                ['source' => 'fallback:keyword', 'query' => ['wd' => '短剧']],
                ['source' => 'fallback:recent', 'query' => []],
            ];
        }

        return [
            ['source' => 'fallback:keyword', 'query' => ['wd' => '短剧']],
            ['source' => 'fallback:recent', 'query' => []],
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function prioritizePoster(array $items): array
    {
        $withPic = [];
        $noPic   = [];
        foreach ($items as $it) {
            $pic = (string) ($it['pic'] ?? $it['pic_thumb'] ?? '');
            if ($pic !== '') {
                $withPic[] = $it;
            } else {
                $noPic[] = $it;
            }
        }

        return array_merge($withPic, $noPic);
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function mapFeedItems(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            $id   = (int) ($it['id'] ?? 0);
            $name = (string) ($it['name'] ?? '');
            $pic  = (string) ($it['pic'] ?? '');
            if ($pic === '') {
                $pic = (string) ($it['pic_thumb'] ?? '');
            }
            $remarks = (string) ($it['remarks'] ?? '');
            $out[]   = [
                'id'            => (string) $id,
                'vod_id'        => $id,
                'title'         => $name,
                'name'          => $name,
                'poster_url'    => $pic,
                'pic'           => $pic,
                'ep'            => $remarks !== '' ? $remarks : '正片',
                'heat'          => (int) ($it['hits'] ?? 0),
                'comment_count' => 0,
                'href'          => $id > 0 ? '/short-drama/' . $id : '#',
                'play_href'     => $id > 0 ? '/play/' . $id . '/1/1.html' : '#',
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $cards
     *
     * @return list<array<string, mixed>>
     */
    private function attachCommentCounts(array $cards): array
    {
        $ids = [];
        foreach ($cards as $c) {
            $id = (int) ($c['vod_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids   = array_values(array_unique($ids));
        $byRid = [];
        if ($ids !== []) {
            try {
                /** @var \think\db\Query $query */
                $query = Db::name('comment');
                $rows  = $query
                    ->field('rid, COUNT(*) AS cnt')
                    ->where('mid', 1)
                    ->whereIn('rid', $ids)
                    ->where('pid', 0)
                    ->where('status', 1)
                    ->group('rid')
                    ->select()
                    ->toArray();
                foreach ($rows as $row) {
                    $byRid[(int) $row['rid']] = (int) $row['cnt'];
                }
            } catch (\Throwable) {
                $byRid = [];
            }
        }

        foreach ($cards as &$card) {
            $id                    = (int) ($card['vod_id'] ?? 0);
            $card['comment_count'] = $byRid[$id] ?? 0;
        }
        unset($card);

        return $cards;
    }

    /**
     * @param array<int, int|string> $seenIds
     */
    private function buildNextCursor(
        int $poolIndex,
        int $page,
        string $order,
        bool $canPage,
        bool $canNextPool,
        int $returnedCount,
        int $perPage,
        int $poolCount,
        array $seenIds,
    ): ?string {
        $seenIds = array_slice(array_values(array_unique(array_map(static fn ($id): int => (int) $id, $seenIds))), -400);
        $base    = static fn (array $extra): array => array_merge(
            ['pool' => $poolIndex, 'page' => $page, 'order' => $order, 'seen' => $seenIds],
            $extra,
        );

        if ($returnedCount >= $perPage && ($canPage || $canNextPool)) {
            if ($canPage) {
                return $this->encodeCursor($base(['pool' => $poolIndex, 'page' => $page + 1, 'order' => $order]));
            }
            $nextPool  = $poolIndex + 1;
            $nextOrder = $nextPool >= $poolCount - 1 ? 'time' : 'hits';

            return $this->encodeCursor($base(['pool' => $nextPool, 'page' => 1, 'order' => $nextOrder]));
        }
        if ($canNextPool && $returnedCount > 0) {
            $nextPool  = $poolIndex + 1;
            $nextOrder = $nextPool >= $poolCount - 1 ? 'time' : 'hits';

            return $this->encodeCursor($base(['pool' => $nextPool, 'page' => 1, 'order' => $nextOrder]));
        }

        return null;
    }

    /**
     * @return array<int, true>
     */
    private function normalizeSeenIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * @return array<string, int|string>|null
     */
    private function decodeCursor(string $cursor): ?array
    {
        $cursor = trim($cursor);
        if ($cursor === '') {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, int|string> $state
     */
    private function encodeCursor(array $state): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($state, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, int>
     */
    private function vodRootTids(string $lang): array
    {
        $tree = $this->types->publicTree(1, $lang);
        $map  = [];
        foreach ($tree as $cat) {
            $map[(string) ($cat['name'] ?? '')] = (int) ($cat['id'] ?? 0);
            foreach ($cat['children'] ?? [] as $ch) {
                $map[(string) ($ch['name'] ?? '')] = (int) ($ch['id'] ?? 0);
            }
        }

        return $map;
    }
}
