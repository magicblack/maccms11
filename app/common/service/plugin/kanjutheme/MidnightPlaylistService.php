<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\MemberPlaylistService;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\Request;

/**
 * 午夜剧场：热门/随机/相似同步列表；智能推荐 `smart/play` 编排后走核心 `MemberPlaylistService` 队列。
 * 手写/图片片单仍用 `POST /api/ai/playlists` + `scope_midnight`（插件不再自带生成任务表）。
 */
final class MidnightPlaylistService
{
    private const ITEM_LIMIT = 8;

    /** 生成等待环封面默认条数（与前台 GEN_ORBIT 槽位同量级）。 */
    private const GEN_COVER_LIMIT = 12;

    private const GEN_COVER_LIMIT_MAX = 16;

    /** 智能推荐拼 theme 时取的影片搜索历史条数。 */
    private const SMART_HISTORY_LIMIT = 8;

    public function __construct(
        private readonly KanjuThemeConfig $themeConfig,
        private readonly VodPublicService $vods,
        private readonly ConfigService $config,
        private readonly UserAuthService $userAuth,
        private readonly MidnightAccess $midnightAccess,
        private readonly SearchService $search,
        private readonly MemberPlaylistService $memberPlaylists,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function playPreset(Request $request, int $userId, string $preset): array
    {
        // 与午夜 feed 同一道门（登录 + 18+ 确认）：配置了午夜分类时这里出的是该分类片库
        $this->midnightAccess->assertAllowed($request);
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        $items    = match ($preset) {
            'top'    => $this->syncList($lang, $identity, ['order' => 'hits']),
            'random' => $this->syncList($lang, $identity, ['order' => 'rnd']),
            default  => throw new ApiException(ErrorCode::ValidationFailed),
        };

        return [
            'items'  => $items,
            'source' => 'preset:' . $preset,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function playSimilar(Request $request, int $userId, int $vodId): array
    {
        $this->midnightAccess->assertAllowed($request);
        if ($vodId <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        // 相似也只在午夜分类池内取，不按种子片的公开 type 扩到全站
        $items = $this->syncList($lang, $identity, ['order' => 'hits']);
        $items = array_values(array_filter($items, static fn (array $it): bool => (int) ($it['vod_id'] ?? 0) !== $vodId));

        return [
            'items'  => array_slice($items, 0, self::ITEM_LIMIT),
            'source' => 'preset:similar',
        ];
    }

    /**
     * AI 智能推荐：午夜分类 + 影片搜索历史拼 theme → 核心 AI 片单任务（202 视图）。
     *
     * @return array<string, mixed>
     */
    public function playSmart(Request $request, int $userId, ?int $count = null): array
    {
        $this->midnightAccess->assertAllowed($request);
        $typeIds = $this->themeConfig->resolvedTypeIds('midnight');
        if ($typeIds === []) {
            throw new ApiException(ErrorCode::KanjuthemeMidnightUnbound);
        }
        if (count($typeIds) > MemberPlaylistService::TYPE_IDS_MAX) {
            $typeIds = array_slice($typeIds, 0, MemberPlaylistService::TYPE_IDS_MAX);
        }

        return $this->memberPlaylists->create($userId, $this->buildSmartTheme($userId), null, $count, $typeIds);
    }

    /**
     * AI 生成片单等待环用的装饰封面：只从插件配置的午夜分类随机抽，优先有海报的条目。
     * 未配置午夜分类或池空时返回空列表（禁止回落全站热门）。
     *
     * @return array{items: list<array<string, mixed>>, source: string}
     */
    public function genCovers(Request $request, int $limit = self::GEN_COVER_LIMIT): array
    {
        $this->midnightAccess->assertAllowed($request);
        $limit    = max(1, min(self::GEN_COVER_LIMIT_MAX, $limit));
        $lang     = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
        $identity = ClientIdentity::resolve($request, $this->userAuth);
        // 多取一些再洗牌，避免按分类顺序总是前几部
        $pool = $this->listMidnight($lang, $identity, [
            'order'    => 'rnd',
            'per_page' => max($limit * 2, 24),
            'page'     => 1,
        ]);

        $withPic = [];
        $noPic   = [];
        foreach ($pool as $row) {
            $pic = trim((string) ($row['pic'] ?? $row['pic_thumb'] ?? ''));
            if ($pic !== '') {
                $withPic[] = $row;
            } else {
                $noPic[] = $row;
            }
        }
        shuffle($withPic);
        shuffle($noPic);

        return [
            'items'  => $this->mapVodItems(array_slice(array_merge($withPic, $noPic), 0, $limit)),
            'source' => 'midnight_gen_covers',
        ];
    }

    /**
     * 只查插件配置的午夜分类；未配置或池空则空列表（与 MidnightFeedService 一致，禁止回落全站）。
     *
     * @param array<string, mixed> $query
     *
     * @return list<array<string, mixed>>
     */
    private function listMidnight(string $lang, string $identity, array $query): array
    {
        $tids = $this->themeConfig->resolvedTypeIds('midnight');
        if ($tids === []) {
            return [];
        }

        $items = [];
        $seen  = [];
        $limit = (int) ($query['per_page'] ?? self::ITEM_LIMIT);
        foreach ($tids as $tid) {
            $one            = $query;
            $one['type_id'] = $tid;
            foreach ($this->vods->list($one, $lang, $identity, true)['items'] as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $items[]   = $row;
                if (count($items) >= $limit) {
                    return $items;
                }
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<array<string, mixed>>
     */
    private function syncList(string $lang, string $identity, array $query): array
    {
        $query += ['per_page' => self::ITEM_LIMIT, 'page' => 1];

        return $this->mapVodItems($this->listMidnight($lang, $identity, $query));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function mapVodItems(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $id  = (int) ($row['id'] ?? 0);
            $pic = (string) ($row['pic'] ?? $row['pic_thumb'] ?? '');
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'vod_id'     => $id,
                'title'      => (string) ($row['name'] ?? ''),
                'poster_url' => $pic,
                'play_href'  => '/play/' . $id . '/1/1.html',
                'href'       => '/play/' . $id . '/1/1.html',
            ];
        }

        return $out;
    }

    /** 服务端 theme：影片搜索历史 mid=1；无历史走兜底句（仍走完整 AI 四阶段）。 */
    private function buildSmartTheme(int $userId): string
    {
        $keywords = [];
        try {
            foreach ($this->search->userHistory($userId, self::SMART_HISTORY_LIMIT) as $row) {
                if ((int) $row['mid'] !== 1) {
                    continue;
                }
                $kw = trim($row['keyword']);
                if ($kw === '' || in_array($kw, $keywords, true)) {
                    continue;
                }
                $keywords[] = $kw;
                if (count($keywords) >= self::SMART_HISTORY_LIMIT) {
                    break;
                }
            }
        } catch (ApiException) {
            // 搜索未启用等：按无历史兜底，不阻断 smart
            $keywords = [];
        }

        $mark = MemberPlaylistService::MIDNIGHT_SMART_THEME_MARK;
        if ($keywords === []) {
            $theme = $mark . "\n请在午夜片库中挑选约 12 部，类型多样、少重复同系列，优先可播正片。";
        } else {
            $joined = implode('；', $keywords);
            $theme  = $mark . "\n用户近期搜索：{$joined}。\n请在午夜片库中挑选约 12 部，贴合上述兴趣，类型多样、少重复同系列，优先可播正片。";
        }

        if (mb_strlen($theme) > MemberPlaylistService::THEME_MAX) {
            $theme = mb_substr($theme, 0, MemberPlaylistService::THEME_MAX);
        }

        return $theme;
    }
}
