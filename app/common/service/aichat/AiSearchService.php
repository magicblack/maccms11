<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\UrlRuleService;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * AI 搜索：扩展词与站内资源（，v10 `AiSearch::buildForSearch()` / `buildForSearchMixed()`，`common/util/AiSearch.php:138-250`）。
 *
 * 返回形状同 v10：`{enabled, query_original, query_merged, expanded_terms, internal_resources, external_resources}`。
 *
 * - `ai_search.enabled` 关闭、查询为空、（单模块时）短于 `min_query_len`、模块不在 `ai_search.module` 里 -> 空载荷（`enabled=false`，`query_merged` = 原查询）。
 * - 扩展词：一次 LLM 调用（JSON，键 `terms`/`keywords`/`key` 任一），去标签、去空、去掉与原查询相同的、去重，最多 `max_terms` 个；`query_merged` = 原查询 + 扩展词按空格拼。
 * - 站内资源：Meilisearch 优先（命中才用），否则 SQL `LIKE` 兜底，按热度倒序；每项 `{title, url, pic, type}`，最多 `internal_result_limit`。
 *   单模块还会按 `semantic_enabled` 做向量重排（以标题为文本）。混合模式（对话 `mid=0`）取影片、文章、漫画三类，不做向量重排。
 * - 同请求内按（模块，查询）缓存，避免一次对话里重复外呼。
 *
 * **与 v10 的差异**：(类别 1) 站内内容的 `tag` 列在 v11 是 `content_tag` 关联，SQL 兜底不匹配标签（Meilisearch 路径照旧）；
 * 内容按质量分重排（`analytics.quality_rank_enabled`，）只作用于影片、文章的 SQL 兜底路径，见 {@see self::applyQualityRank()}；v10 `external_resources` 恒为空数组（遗留 Google site: 链接已废），这里同。
 */
final class AiSearchService
{
    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiSearchLlm $llm,
        private readonly AiEmbeddingRerank $rerank,
        private readonly MeiliSearchGateway $meili,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /** @return array<string, mixed> */
    public function buildForSearchMixed(string $wd): array
    {
        $cfg = $this->configService->get('ai_search');
        $wd  = trim($wd);
        if ($wd === '' || !(bool) $cfg['enabled']) {
            return $this->emptyPayload($wd);
        }
        $memoKey = 'mixed' . "\x1e" . mb_strtolower($wd);
        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $expansion = [];
        if (mb_strlen($wd) >= (int) $cfg['min_query_len'] && $this->moduleEnabled($cfg, 'vod')) {
            $expansion = $this->expandTerms('vod', $wd);
        }
        $merged   = $this->mergeQuery($wd, $expansion);
        $internal = [];
        foreach (['vod', 'art', 'manga'] as $module) {
            if ($this->moduleEnabled($cfg, $module)) {
                $internal = array_merge($internal, $this->internalResources($module, $wd, $merged));
            }
        }

        return $this->memo[$memoKey] = [
            'enabled'            => true,
            'query_original'     => $wd,
            'query_merged'       => $merged,
            'expanded_terms'     => $expansion,
            'internal_resources' => $internal,
            'external_resources' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function buildForSearch(string $module, string $wd): array
    {
        $cfg    = $this->configService->get('ai_search');
        $module = strtolower($module);
        $wd     = trim($wd);
        if ($wd === '' || !$this->moduleEnabled($cfg, $module) || mb_strlen($wd) < (int) $cfg['min_query_len']) {
            return $this->emptyPayload($wd);
        }
        $memoKey = $module . "\x1e" . mb_strtolower($wd);
        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $expansion = $this->expandTerms($module, $wd);
        $merged    = $this->mergeQuery($wd, $expansion);
        $internal  = $this->internalResources($module, $wd, $merged);
        $internal  = $this->rerank->rerank($wd, $internal, static fn (array $item): string => (string) ($item['title'] ?? ''));

        return $this->memo[$memoKey] = [
            'enabled'            => true,
            'query_original'     => $wd,
            'query_merged'       => $merged,
            'expanded_terms'     => $expansion,
            'internal_resources' => $internal,
            'external_resources' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function emptyPayload(string $wd): array
    {
        return ['enabled' => false, 'query_original' => $wd, 'query_merged' => $wd, 'expanded_terms' => [], 'internal_resources' => [], 'external_resources' => []];
    }

    public function detailUrl(string $type, int $id): string
    {
        try {
            return $this->urlRuleService->build($type, ['id' => $id]);
        } catch (Throwable) {
            return '';
        }
    }

    public function imageUrl(string $pic): string
    {
        return LegacyApiSupport::imageUrl($pic);
    }

    /** 质量重排的候选池大小（v10 `limit(30)`，大于最终条数给重排留空间）。 */
    private const QUALITY_POOL = 30;

    private function qualityRankEnabled(): bool
    {
        return (bool) $this->configService->get('analytics')['quality_rank_enabled'];
    }

    /**
     * 稳定重排（v10 `applyQualityRank()`）：按 `content_quality_score.total_score` 降序，缺分视为 -1（排最后），同分保持原热度顺序，截前 `$limit`。质量分查询失败（表缺失、库抖动）时回退为不带质量分的热度顺序并记日志（v11 额外收紧：v10 无降级，整段失败会吞掉站内结果）。
     *
     * @param array<int, array<string, mixed>> $rows 已按热度取的候选行
     *
     * @return list<array<string, mixed>>
     */
    private function applyQualityRank(int $mid, array $rows, int $limit): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

        try {
            $scores = $ids === [] ? [] : array_map('floatval', Db::name('content_quality_score')->where('mid', $mid)->whereIn('rid', $ids)->column('total_score', 'rid'));
        } catch (Throwable $e) {
            // 质量分只是可选增强：查询失败时保持热度顺序，不能把已经取到的候选整页丢掉。
            Log::warning('ai_search.quality_rank_failed ' . $e::class);

            return array_slice(array_values($rows), 0, $limit);
        }

        $indexed = [];
        foreach ($rows as $i => $row) {
            $indexed[] = ['row' => $row, 'i' => $i, 's' => $scores[(int) $row['id']] ?? -1.0];
        }
        usort($indexed, static fn (array $a, array $b): int => $a['s'] === $b['s'] ? $a['i'] <=> $b['i'] : ($b['s'] <=> $a['s']));

        return array_map(static fn (array $it): array => $it['row'], array_slice($indexed, 0, $limit));
    }

    /**
     * LLM 扩展检索词（也是 AI 找片智能档 `semantic_expand` 工具的实现，）。走 `AiSearchLlm`（每请求外呼上限、熔断记账）；
     * 未配置或失败返回空数组。
     *
     * @return list<string>
     */
    public function expandTerms(string $module, string $wd): array
    {
        $maxTerms = max(1, (int) $this->configService->get('ai_search')['max_terms']);
        $content  = $this->llm->chat([
            ['role' => 'system', 'content' => 'Return strict JSON with key terms as an array of concise search terms.'],
            ['role' => 'user', 'content' => "Module: {$module}\nQuery: {$wd}\nReturn 1-{$maxTerms} related terms in the same language as the query."],
        ], 0.2, true);
        if ($content === '') {
            return [];
        }
        $parsed = json_decode($content, true);
        if (!is_array($parsed)) {
            return [];
        }
        $terms = [];
        foreach (['terms', 'keywords', 'key'] as $key) {
            if (isset($parsed[$key]) && is_array($parsed[$key])) {
                $terms = $parsed[$key];
                break;
            }
        }
        $out = [];
        foreach ($terms as $term) {
            if (!is_scalar($term)) {
                continue;
            }
            $term = trim(strip_tags((string) $term));
            if ($term === '' || $term === $wd) {
                continue;
            }
            $out[] = $term;
        }

        return array_slice(array_values(array_unique($out)), 0, $maxTerms);
    }

    /**
     * @param list<string> $expansion
     */
    private function mergeQuery(string $wd, array $expansion): string
    {
        if ($expansion === []) {
            return $wd;
        }

        return implode(' ', array_unique(array_filter(array_merge([$wd], $expansion))));
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function moduleEnabled(array $cfg, string $module): bool
    {
        return (bool) $cfg['enabled'] && in_array($module, (array) $cfg['module'], true);
    }

    /**
     * @return list<array{title: string, url: string, pic: string, type: string}>
     */
    private function internalResources(string $module, string $wd, string $merged): array
    {
        $mid = AiChatCatalog::midByModule($module);
        $cat = $mid !== null ? AiChatCatalog::forMid($mid) : null;
        if ($mid === null || $cat === null) {
            return [];
        }
        $limit = max(1, (int) $this->configService->get('ai_search')['internal_result_limit']);

        $ids = null;
        $hit = $this->meili->search($merged !== '' ? $merged : $wd, [$mid], $limit, 0, true);
        if ($hit !== null && $hit['items'] !== []) {
            $ids = array_values(array_unique(array_map(static fn (array $i): int => $i['id'], $hit['items'])));
        }

        $table = $cat['table'];
        $rows  = [];
        try {
            if ($ids !== null) {
                $byId = [];
                foreach (Db::name($table)->field('id,name,pic')->where('status', 1)->whereNull('recycled_at')->whereIn('id', $ids)->select()->toArray() as $row) {
                    $byId[(int) $row['id']] = $row;
                }
                foreach ($ids as $id) {
                    if (isset($byId[$id])) {
                        $rows[] = $byId[$id];
                    }
                }
            }
            if ($rows === []) {
                $like   = '%' . addcslashes($wd, '%_\\') . '%';
                $ranked = $this->qualityRankEnabled() && in_array($mid, [1, 2], true);
                $rows   = Db::name($table)->field('id,name,pic')->where('status', 1)->whereNull('recycled_at')
                    ->where(function ($q) use ($cat, $like, $mid): void {
                        foreach ($cat['searchColumns'] as $col) {
                            $q->whereOr($col, 'like', $like);
                        }
                        if ($mid === 1) {
                            $q->whereOr('id', 'in', static function ($sub) use ($like): void {
                                $sub->name('vod_person')->where('name', 'like', $like)->field('vod_id');
                            });
                        }
                    })
                    ->order('hits', 'desc')->order('id', 'desc')->limit($ranked ? max(self::QUALITY_POOL, $limit) : $limit)->select()->toArray();
                if ($ranked) {
                    $rows = $this->applyQualityRank($mid, $rows, $limit);
                }
            }
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'title' => (string) $row['name'],
                'url'   => $this->detailUrl($cat['type'], (int) $row['id']),
                'pic'   => (string) $row['pic'],
                'type'  => $cat['type'],
            ];
        }

        return $out;
    }
}
