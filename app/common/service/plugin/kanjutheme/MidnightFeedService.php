<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\service\ConfigService;
use app\common\service\ContentVoteService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\Request;
use think\facade\Db;

/**
 * 午夜剧场「动态」竖滑 feed：读插件配置 midnight_type_id 分类片库，评论数走 chat_message。
 */
final class MidnightFeedService
{
    private const DEFAULT_LIMIT = 12;

    public function __construct(
        private readonly KanjuThemeConfig $themeConfig,
        private readonly VodPublicService $vods,
        private readonly ConfigService $config,
        private readonly UserAuthService $userAuth,
        private readonly MidnightAccess $midnightAccess,
        private readonly ContentVoteService $contentVote,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string, pool_refreshed_at: string, source: string}
     */
    public function feed(Request $request, int $limit = self::DEFAULT_LIMIT, string $cursor = ''): array
    {
        $this->midnightAccess->assertAllowed($request);

        $limit    = max(1, min(50, $limit));
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        // ：当前访客没有列表权限的午夜分类不进池，不让一个分类把整个 feed 变成 403；全部无权限同「未配置」。
        $plan = array_values(array_filter(
            $this->poolPlan(),
            fn (array $pool): bool => $this->vods->canListType((int) $pool['query']['type_id'], $identity),
        ));
        if ($plan === []) {
            return [
                'items'             => [],
                'next_cursor'       => null,
                'pool_refreshed_at' => date('c'),
                'source'            => 'midnight_unconfigured',
            ];
        }

        $reqOrder = (string) $request->get('order', '');
        $state    = $this->decodeCursor($cursor);
        if ($state === null) {
            $state = [
                'pool'  => 0,
                'page'  => 1,
                'order' => $reqOrder === 'time' ? 'time' : 'hits',
                'seen'  => [],
            ];
        }
        $seen = $this->normalizeSeenIds($state['seen'] ?? []);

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
            $result         = $this->vods->list($query, $lang, $identity, true);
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
            $usedOrder = $order;
        }

        $rawItems = $this->prioritizePoster($rawItems);
        $cards    = $this->mapFeedItems($rawItems);
        $cards    = $this->attachChatCounts($cards);
        $cards    = $this->attachLikeCounts($cards);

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
     * @return list<array{source: string, query: array<string, mixed>}>
     */
    private function poolPlan(): array
    {
        $tids = $this->themeConfig->resolvedTypeIds('midnight');
        if ($tids === []) {
            return [];
        }

        $plan = [];
        foreach ($tids as $one) {
            $plan[] = ['source' => 'midnight_type_id:' . $one, 'query' => ['type_id' => $one]];
        }

        return $plan;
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
            $updated = (string) ($it['updated_at'] ?? $it['created_at'] ?? '');
            $out[]   = [
                'id'            => (string) $id,
                'vod_id'        => $id,
                'title'         => $name,
                'name'          => $name,
                'poster_url'    => $pic,
                'pic'           => $pic,
                'ep'            => $remarks !== '' ? $remarks : '',
                'caption'       => $remarks,
                'heat'          => (int) ($it['hits'] ?? 0),
                'comment_count' => 0,
                'like_count'    => 0,
                'published_at'  => $updated !== '' ? $updated : date('c'),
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
    private function attachLikeCounts(array $cards): array
    {
        $ids = [];
        foreach ($cards as $c) {
            $id = (int) ($c['vod_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return $cards;
        }

        try {
            $diggs = $this->contentVote->displayedDiggMany('vod', $ids);
        } catch (\Throwable) {
            $diggs = [];
        }

        foreach ($cards as &$card) {
            $id                 = (int) ($card['vod_id'] ?? 0);
            $card['like_count'] = (int) ($diggs[$id]['up'] ?? 0);
        }
        unset($card);

        return $cards;
    }

    /**
     * @param list<array<string, mixed>> $cards
     *
     * @return list<array<string, mixed>>
     */
    private function attachChatCounts(array $cards): array
    {
        $ids = [];
        foreach ($cards as $c) {
            $id = (int) ($c['vod_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids   = array_values(array_unique($ids));
        $byVid = [];
        if ($ids !== []) {
            try {
                /** @var \think\db\Query $query */
                $query = Db::name('chat_message');
                $rows  = $query
                    ->field('vod_id, COUNT(*) AS cnt')
                    ->whereIn('vod_id', $ids)
                    ->where('status', 1)
                    ->group('vod_id')
                    ->select()
                    ->toArray();
                foreach ($rows as $row) {
                    $byVid[(int) $row['vod_id']] = (int) $row['cnt'];
                }
            } catch (\Throwable) {
                $byVid = [];
            }
        }

        foreach ($cards as &$card) {
            $id                    = (int) ($card['vod_id'] ?? 0);
            $card['comment_count'] = $byVid[$id] ?? 0;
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

            return $this->encodeCursor($base(['pool' => $poolIndex + 1, 'page' => 1, 'order' => $order]));
        }
        if ($canNextPool && $returnedCount > 0) {
            return $this->encodeCursor($base(['pool' => $poolIndex + 1, 'page' => 1, 'order' => $order]));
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
     * @return array<string, int|string|list<int>>|null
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
     * @param array<string, int|string|list<int>> $state
     */
    private function encodeCursor(array $state): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($state, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
