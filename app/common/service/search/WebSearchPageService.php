<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ArtPublicService;
use app\common\service\SearchService;
use app\common\service\WebsitePublicService;
use app\common\util\ContentListOrder;

/**
 * 前台搜索页（`/search`、`/{lang}/search` 与 v10 `<模块>/search`、`ajax_search` 旧地址）的取数编排。
 *
 * v10 的搜索页不是一个统一接口：
 * - 影片搜索页（默认模板 `vod/search.html` + `asset/js/vod-search-page.js`）调 `api.php/search/index?module=all`，
 *   **不带 wd 时 200 显示空结果**，`by=time|hits|score` 在前端对**本页结果**排序（JS `N()`：按 `time`/`hits`/`score` 降序）；
 * - 文章、网址搜索页（`art/search`、`website/search`）是模板里的分页列表标签（`{maccms:website paging="yes"}` →
 *   `listCacheData()`），读请求里的 `wd/tag/class/level/letter/by/order`（网址另有 `area/lang/ids/name`），**不要求 wd**，
 *   不带 wd 时分页列出全部，`by`/`order` 是整个列表的排序。
 *
 * 所以这里分两条路：文章/网址在「没有 wd」或「带了附加条件」时走各自的公开列表（`ArtPublicService::list()`/
 * `WebsitePublicService::list()`，与分类页同一套 v10 `listCacheData()` 筛选），否则走统一搜索 `SearchService::search()`
 * 再按 `by`/`order` 对本页排序；其它模块不带 wd 时返回空结果（200）。API（`GET /api/search`）的空关键词 422 不变。
 *
 * 与 v10 的差别：统一搜索只在**显式**带了 `by` 时才对本页重排（v10 JS 缺省也按 `time` 排）。MySQL 路径本来就是
 * `updated_at DESC`，两者结果相同；只有 Meili 路径（相关度序）在不带 `by` 时保留相关度。
 */
final class WebSearchPageService
{
    /** 搜索页认的排序：v10 `by` 只有这三个（`vod/search.html:29-40`）。 */
    public const BY_VALUES = ['time', 'hits', 'score'];

    /** 模块 => 该模块搜索页认的附加条件（v10 `listCacheData()` 的分页参数；网址的 `lang` 换名为 `website_lang`，避开界面语言）。 */
    public const FILTER_KEYS = [
        'art'     => ['tag', 'class', 'level', 'letter'],
        'website' => ['tag', 'class', 'level', 'letter', 'area', 'website_lang', 'ids', 'name'],
    ];

    /** 统一搜索的查询键（`SearchService::ALLOWED_LIST_KEYS` 的子集，`lang` 由路由前缀决定）。 */
    private const SEARCH_KEYS = ['wd', 'module', 'page', 'per_page'];

    public function __construct(
        private readonly SearchService $searchService,
        private readonly ArtPublicService $artPublicService,
        private readonly WebsitePublicService $websitePublicService,
    ) {
    }

    /**
     * 浏览器查询串 → 本页认的键（其余丢弃，避免 `submit=` 之类整页 422）。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, string>
     */
    public static function normalizeQuery(array $raw): array
    {
        $out = [];
        foreach (self::SEARCH_KEYS as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])) {
                $out[$key] = (string) $raw[$key];
            }
        }
        // 文章/网址是 v10 列表标签，`by` 认 listCacheData() 的全部排序列；其余模块只认搜索页的三个。
        $by        = isset($raw['by']) && is_string($raw['by']) ? strtolower(trim($raw['by'])) : '';
        $byAllowed = isset(self::FILTER_KEYS[$out['module'] ?? '']) ? array_keys(ContentListOrder::COLUMNS) : self::BY_VALUES;
        if (in_array($by, $byAllowed, true)) {
            $out['by'] = $by;
        }
        $order = isset($raw['order']) && is_string($raw['order']) ? strtolower(trim($raw['order'])) : '';
        if (in_array($order, ['asc', 'desc'], true)) {
            $out['order'] = $order;
        }
        foreach (self::FILTER_KEYS[$out['module'] ?? ''] ?? [] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                $out[$key] = trim($raw[$key]);
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $query     {@see self::normalizeQuery()} 的结果
     * @param array<int, int>       $excludeTypeIds 按会员组隐藏的分类（`PopedomFilterService::hiddenTypeIds()`）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws \app\common\exception\ApiException search_disabled / validation_failed / search_verification_required / forbidden
     */
    public function page(array $query, string $lang, string $identity, int $userId, array $excludeTypeIds, bool $skipVerify, ?string $verifyToken = null): array
    {
        $module  = $query['module'] ?? 'all';
        $wd      = trim($query['wd'] ?? '');
        $filters = array_intersect_key($query, array_flip(self::FILTER_KEYS[$module] ?? []));

        if (isset(self::FILTER_KEYS[$module]) && ($wd === '' || $filters !== [])) {
            $this->searchService->assertWebListAllowed($skipVerify, $verifyToken);
            $this->searchService->logWebKeyword($wd, $module, $lang, $userId);

            return $this->listModule($module, $wd, $filters, $query, $lang, $identity);
        }

        if ($wd === '') {
            $this->searchService->assertWebListAllowed($skipVerify, $verifyToken);

            return ['items' => [], 'total' => 0, 'page' => max(1, (int) ($query['page'] ?? 1)), 'per_page' => max(1, (int) ($query['per_page'] ?? 20))];
        }

        $result = $this->searchService->search(array_intersect_key($query, array_flip(self::SEARCH_KEYS)), $lang, $userId, $verifyToken, $excludeTypeIds, $skipVerify);
        if (isset($query['by'])) {
            $result['items'] = self::sortItems($result['items'], $query['by'], $query['order'] ?? 'desc');
        }

        return $result;
    }

    /**
     * v10 `vod-search-page.js` 的 `N()`：本页结果按 `by` 排序；`order=asc` 时升序。同值保持原顺序（`usort` 在 PHP 8 稳定）。
     *
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sortItems(array $items, string $by, string $order): array
    {
        $key = static fn (array $item): float|string => match ($by) {
            'hits'  => (float) ($item['hits'] ?? 0),
            'score' => (float) ($item['score'] ?? 0),
            default => (string) ($item['updated_at'] ?? ''),
        };
        usort($items, static fn (array $a, array $b): int => $order === 'asc' ? $key($a) <=> $key($b) : $key($b) <=> $key($a));

        return $items;
    }

    /**
     * @param array<string, string> $filters
     * @param array<string, string> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function listModule(string $module, string $wd, array $filters, array $query, string $lang, string $identity): array
    {
        $listQuery = $filters;
        if ($wd !== '') {
            $listQuery['wd'] = $wd;
        }
        foreach (['page', 'per_page'] as $key) {
            if (isset($query[$key])) {
                $listQuery[$key] = $query[$key];
            }
        }
        $listQuery['order'] = $query['by']    ?? 'time';
        $listQuery['sort']  = $query['order'] ?? 'desc';

        $result = $module === 'art'
            ? $this->artPublicService->list($listQuery, $lang, $identity)
            : $this->websitePublicService->list($listQuery, $lang);

        $result['items'] = array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'module'     => $module,
            'type_id'    => (int) ($row['type_id'] ?? 0),
            'name'       => (string) ($row['name'] ?? ''),
            'pic'        => (string) ($row['pic'] ?? ''),
            'pic_thumb'  => (string) ($row['pic_thumb'] ?? ''),
            'remarks'    => (string) ($row['remarks'] ?? ''),
            'score'      => (float) ($row['score'] ?? 0),
            'hits'       => (int) ($row['hits'] ?? 0),
            'updated_at' => $row['updated_at'] ?? null,
        ], $result['items']);

        return $result;
    }
}
