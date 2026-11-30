<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\enum\SearchMatchProfile;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\CacheKey;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Search.php`（挂 `PublicApi` trait，
 * `index`/`suggest` 两个公开方法）兼容层（阶段 19L「v10 旧入口兼容」计划
 * 批次五，设计文档第 16 节）。游客可访问。
 *
 * - 校验顺序、各失败分支的 code/msg 照抄 v10：`wd` 为空 1001 → 搜索关闭
 *   999 → 关键字经 `format_sql_string()`（index）/`mac_filter_xss()`
 *   （suggest）后为空 1001 → 限流 1004。
 * - 命中与排序复用 v11 `SearchService::locate()`（Meili 主路径 + MySQL
 *   降级，只取已发布未回收）；v10 的 MySQL 回退匹配 `name|en|actor|director`
 *   等列，由 SearchMatchProfile 分别指定 index 与 suggest 的固定匹配列。
 * - 结果缓存固定 300 秒；缓存命中不计限流。index 与 suggest 共用每 IP
 *   配额，阈值/窗口取 search.rate_max/rate_window，出厂为 v10 的 30/60。
 */
final class LegacySearchApiService extends AbstractLegacyApiService
{
    /** v10 `lang('vod'|'art'|'manga')`。 */
    private const MODULE_NAMES = ['vod' => 'vod', 'art' => 'art', 'manga' => 'manga'];

    /** v10 `$kindRichMeta[<kind>]['field']`。 */
    private const RICH_FIELDS = [
        'vod' => [
            'vod_id', 'vod_name', 'vod_en', 'vod_sub', 'vod_pic', 'vod_actor', 'vod_director', 'vod_remarks', 'vod_duration', 'vod_score',
            'vod_area', 'vod_year', 'vod_class', 'vod_blurb', 'vod_time', 'vod_hits', 'type_id', 'type_id_1',
        ],
        'art' => [
            'art_id', 'art_name', 'art_sub', 'art_pic', 'art_tag', 'art_class', 'art_blurb', 'art_time', 'art_hits', 'art_score', 'type_id',
            'type_id_1',
        ],
        'manga' => [
            'manga_id', 'manga_name', 'manga_en', 'manga_sub', 'manga_pic', 'manga_tag', 'manga_class', 'manga_blurb', 'manga_time',
            'manga_hits', 'manga_score', 'manga_remarks', 'type_id', 'type_id_1',
        ],
    ];

    private const RATE_DOMAIN = 'legacy_api_search';

    private const RESULT_CACHE_TTL = 300;

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly LegacySuggest $suggest,
        private readonly SearchService $searchService,
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CacheKey $cacheKey,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'   => $this->index($request),
            'suggest' => $this->suggestAll($request),
            default   => null,
        };
    }

    private function index(Request $request): Response
    {
        $params = self::params($request);

        $wd = $this->searchService->normalizeKeyword(self::keyword($params));
        if ($wd === '' || $wd === '0') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_wd_required'));
        }
        if (!$this->searchEnabled()) {
            return LegacyApiEnvelope::fail(999, LegacyLang::t('legacy/search_closed'));
        }

        $module = strtolower(self::strParam($params, 'module', 'all'));
        if (!in_array($module, ['all', 'vod', 'art', 'manga'], true)) {
            $module = 'all';
        }
        $limit  = max(1, min(50, self::intParam($params, 'limit', 10)));
        $page   = max(1, self::intParam($params, 'page', 1));
        $offset = ($page - 1) * $limit;

        $wd     = mb_substr($wd, 0, 50);
        $safeWd = LegacyApiSupport::formatSqlString($wd);
        if ($safeWd === '' || $safeWd === '0') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_wd_invalid'));
        }

        $cacheId = $this->cacheKey->make('legacy-search', '_', 'index:' . hash('sha256', (string) json_encode([$wd, $module, $page, $limit])));
        $cached  = $this->cacheKey->get($cacheId);
        if (is_array($cached)) {
            $cached['wd'] = $wd;
            return LegacyApiEnvelope::ok($cached, LegacyLang::t('legacy/search_ok'));
        }

        if (($limited = $this->rateLimited($request)) !== null) {
            return $limited;
        }

        $result = ['wd' => $wd, 'module' => $module, 'page' => $page, 'limit' => $limit];
        foreach ($module === 'all' ? ['vod', 'art', 'manga'] : [$module] as $kind) {
            $result[$kind] = $this->searchKind($kind, $safeWd, $offset, $limit);
        }

        $this->cacheKey->put($cacheId, $result, self::RESULT_CACHE_TTL);
        return LegacyApiEnvelope::ok($result, LegacyLang::t('legacy/search_ok'));
    }

    /**
     * @return array{total: int, list: array<int, array<string, mixed>>}
     */
    private function searchKind(string $kind, string $wd, int $offset, int $limit): array
    {
        ['ids' => $ids, 'total' => $total] = $this->searchService->locate($wd, $kind, $offset, $limit, false, SearchMatchProfile::LegacyIndex);
        if ($ids === []) {
            return ['total' => $total, 'list' => []];
        }

        $byId = [];
        foreach (Db::name($kind)->whereIn('id', $ids)->where('status', 1)->whereNull('recycled_at')->select()->toArray() as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        $rows = $this->rows->rows($kind, $ordered, self::RICH_FIELDS[$kind]);
        if ($kind === 'vod') {
            $rows = $this->support->appendVipExclusive($rows);
        }

        $list = [];
        foreach ($rows as $v) {
            $list[] = $this->richItem($kind, $v);
        }

        return ['total' => $total, 'list' => $list];
    }

    /**
     * v10 `rowsToRichItems()`：三个模块统一成同一组 22 个键，模块没有的
     * 字段给空串/0。
     *
     * @param array<string, mixed> $v
     *
     * @return array<string, mixed>
     */
    private function richItem(string $kind, array $v): array
    {
        $isVod   = $kind === 'vod';
        $isManga = $kind === 'manga';
        $id      = (int) $v[$kind . '_id'];

        return [
            'id'                    => $id,
            'name'                  => (string) $v[$kind . '_name'],
            'en'                    => $kind === 'art' ? '' : (string) $v[$kind . '_en'],
            'sub'                   => (string) $v[$kind . '_sub'],
            'pic'                   => LegacyApiSupport::imageUrl($v[$kind . '_pic']),
            'actor'                 => $isVod ? (string) $v['vod_actor'] : '',
            'director'              => $isVod ? (string) $v['vod_director'] : '',
            'remarks'               => ($isVod || $isManga) ? (string) $v[$kind . '_remarks'] : '',
            'score'                 => (string) $v[$kind . '_score'],
            'area'                  => $isVod ? (string) $v['vod_area'] : '',
            'year'                  => $isVod ? (string) $v['vod_year'] : '',
            'class'                 => (string) $v[$kind . '_class'],
            'tag'                   => $isVod ? '' : (string) $v[$kind . '_tag'],
            'blurb'                 => (string) $v[$kind . '_blurb'],
            'time'                  => (int) $v[$kind . '_time'],
            'hits'                  => (int) $v[$kind . '_hits'],
            'link'                  => $this->support->contentLink($kind, $id, (string) ($v[$kind . '_en'] ?? ''), (int) $v['type_id']),
            'type_id'               => (int) $v['type_id'],
            'type_id_1'             => (int) $v['type_id_1'],
            'type_is_vip_exclusive' => $isVod ? (int) $v['type_is_vip_exclusive'] : 0,
            'module'                => $kind,
            'module_name'           => LegacyLang::t(self::MODULE_NAMES[$kind]),
        ];
    }

    private function suggestAll(Request $request): Response
    {
        $params = self::params($request);

        $wd = $this->searchService->normalizeKeyword(self::keyword($params));
        if ($wd === '' || $wd === '0') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_wd_required'));
        }
        if (!$this->searchEnabled()) {
            return LegacyApiEnvelope::fail(999, LegacyLang::t('legacy/search_closed'));
        }

        $limit    = max(1, min(10, self::intParam($params, 'limit', 5)));
        $wdFilter = LegacyApiSupport::filterXss(mb_substr($wd, 0, 50));
        if ($wdFilter === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_wd_invalid'));
        }

        $cacheId = $this->cacheKey->make('legacy-search', '_', 'suggest:' . hash('sha256', (string) json_encode([$wdFilter, $limit])));
        $cached  = $this->cacheKey->get($cacheId);
        if (is_array($cached)) {
            $cached['wd'] = $wd;
            return LegacyApiEnvelope::ok($cached, LegacyLang::t('obtain_ok'));
        }

        if (($limited = $this->rateLimited($request)) !== null) {
            return $limited;
        }

        $suggestions = [];
        foreach (['vod', 'art', 'manga'] as $kind) {
            foreach ($this->suggest->slimItems($kind, $wdFilter, $limit)['list'] as $it) {
                $suggestions[] = [
                    'id'          => (int) $it['id'],
                    'name'        => (string) $it['name'],
                    'en'          => (string) $it['en'],
                    'pic'         => (string) $it['pic'],
                    'link'        => (string) $it[$kind . '_link'],
                    'module'      => $kind,
                    'module_name' => LegacyLang::t(self::MODULE_NAMES[$kind]),
                ];
            }
        }

        $result = ['wd' => $wd, 'total' => count($suggestions), 'list' => $suggestions];
        $this->cacheKey->put($cacheId, $result, self::RESULT_CACHE_TTL);
        return LegacyApiEnvelope::ok($result, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `trim($param['wd'] ?? '')` 后截到 50 个字符。
     *
     * @param array<string, mixed> $params
     */
    private static function keyword(array $params): string
    {
        $wd = trim(is_scalar($params['wd'] ?? null) ? (string) $params['wd'] : '');

        return mb_strlen($wd) > 50 ? mb_substr($wd, 0, 50) : $wd;
    }

    private function searchEnabled(): bool
    {
        return (bool) $this->configService->get('search')['enabled'];
    }

    /**
     * v10 `checkRateLimit()`：按来源 IP 固定窗口计数，超限
     * `{"code":1004,"msg":"请求过于频繁，请稍后再试"}`。
     */
    private function rateLimited(Request $request): ?Response
    {
        $cfg = $this->configService->get('search');

        try {
            $this->rateLimiter->assert(
                self::RATE_DOMAIN,
                'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request)),
                (int) $cfg['rate_max'],
                (int) $cfg['rate_window'],
            );
        } catch (ApiException $e) {
            if ($e->code() !== ErrorCode::TooManyRequests) {
                throw $e;
            }

            return LegacyApiEnvelope::fail(1004, LegacyLang::t('legacy/too_many_requests'));
        }

        return null;
    }
}
