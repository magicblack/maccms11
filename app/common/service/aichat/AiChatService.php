<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\aichat\external\ExternalFederationService;
use app\common\service\ConfigService;
use app\common\service\search\MeiliSearchGateway;
use think\facade\Db;
use Throwable;

/**
 * AI 对话载荷：站内卡片、站内匹配、正文、补充解读、相关链接、
 * AI 外部参考、外部卡片、推荐追问、追踪号。门槛（限频、验证码、预算、熔断）不在这里，见 {@see AiChatLimiter} 与 `AiChatGate`。
 *
 * 外呼顺序与 v10 一致（扩展词 -> 向量重排 -> AI 外部参考 -> 关键词概述 -> 补充解读），共用每请求外呼上限（`llm_call_cap`，见 {@see AiSearchLlm}），
 * 超限的外呼静默跳过、对应字段为空，不报错。
 *
 * **卡片排序**（v10 `buildAiChatRankedRowsForMid()`）：查询 = 原问题 + 扩展词（去重去空，最多 6 个），第 i 个查询权重 `max(0.35, 1 - 0.18 i)`。
 * Meilisearch 优先：第 pos 个命中得分 `权重 × (1.2 - min(1, 0.04 pos))`，同一条取最高分；SQL 兜底：名称/英文名完全相等 +2.4、名称包含 +1.6、英文名包含 +1.1、
 * 演员/作者包含 +0.8（均乘权重），再加热度项 `min(log(1 + hits), 10) × 0.06`。同分按热度、再按 id 倒序。之后按 `semantic_enabled` 向量重排。
 * 混合模式（`mid=0`）取影片、文章、漫画各取候选后合并再排。
 *
 * **与 v10 的差异**：(类别 1) 站外目录联合（TMDB/豆瓣/IMDb，）已接，见 {@see ExternalFederationService}；
 * AniList/Google Books 目录链接已接，见 {@see AiCatalogLinkFetcher}；质量分重排仍未接。(类别 3) 链接 URL 必须是 http/https 且无 `javascript:` 等协议——v10 对站内卡片 URL 不校验，
 * 这里站内 URL 一律来自 URL 规则生成，AI 返回的外部 URL 逐个校验；(类别 1) 响应的失败路径用统一失败信封，不再塞 `data: emptyPayload()`。
 */
final class AiChatService
{
    private const ZH_LANGS = ['zh'];

    /** 对话 `mid` 取值：0 混合，其余见 {@see AiChatCatalog::MODULE_BY_MID}。 */
    public const MIDS = [0, 1, 2, 3, 8, 9, 11, 12];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiSearchLlm $llm,
        private readonly AiSearchService $aiSearch,
        private readonly AiEmbeddingRerank $rerank,
        private readonly MeiliSearchGateway $meili,
        private readonly ExternalFederationService $federation,
        private readonly AiCatalogLinkFetcher $catalogLinks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(string $question, int $mid, int $limit): array
    {
        $this->llm->beginRequest();

        $mid          = AiChatCatalog::normalizeMid($mid);
        $responseLang = $this->resolveResponseLanguage($question);
        $module       = $mid === 0 ? 'mixed' : (AiChatCatalog::MODULE_BY_MID[$mid] ?? 'mixed');
        $searchMeta   = ['expanded_terms' => [], 'external_resources' => [], 'query_merged' => ''];

        try {
            if ($mid === 0) {
                $searchMeta = $this->aiSearch->buildForSearchMixed($question);
            } elseif ($module !== 'mixed') {
                $searchMeta = $this->aiSearch->buildForSearch($module, $question);
            }
        } catch (Throwable) {
            $searchMeta = ['expanded_terms' => [], 'external_resources' => [], 'query_merged' => ''];
        }

        $cards = $this->buildCards($question, $mid, $limit, $searchMeta);

        // 站外目录联合：关键词优先用合并后的查询（原问题 + 扩展词），v10 同。目录链接用原问题，见 {@see AiCatalogLinkFetcher}。
        $extKeyword        = trim((string) ($searchMeta['query_merged'] ?? '')) !== '' ? trim((string) $searchMeta['query_merged']) : trim($question);
        $externalFederated = $this->federation->searchAndStore($extKeyword, $module, ['limit' => 6]);
        $catalogLinks      = $this->catalogLinks->fetchAll($question);
        $aiSearchResults   = $this->requestAiSearchResults($question, $module, $cards, $responseLang);

        return [
            'tag'              => $this->buildTag($module),
            'cms_hit'          => $cards !== [],
            'cms_count'        => count($cards),
            'cards'            => $cards,
            'internal_results' => $this->buildInternalResults($searchMeta, $cards),
            'content'          => $this->buildContent($question, $cards, $searchMeta, $aiSearchResults, $externalFederated, $responseLang),
            'enriched_answer'  => $this->buildEnrichedAnswer($question, $cards, $module, $searchMeta, $responseLang),
            'related_links'    => $this->buildRelatedLinks($cards, $searchMeta, $aiSearchResults, $externalFederated, $responseLang, $catalogLinks),
            'ai_results'       => $aiSearchResults,
            'external_results' => $externalFederated,
            'external_cards'   => $this->buildExternalCards($externalFederated, $aiSearchResults),
            'suggestions'      => $this->buildSuggestions($question, $cards, $module, $responseLang),
            'trace_id'         => 'chat_' . date('Ymd_His') . '_' . substr(md5($question . microtime(true)), 0, 8),
        ];
    }

    /**
     * AI 找片的片库召回：与对话卡片同一套检索与打分（{@see rankedRowsForMid()}），可加结构化过滤、可关掉向量重排
     * （快速档不调模型）。`sources` 是各检索源的状态：`meili` = `hit`/`miss`（未开启、熔断、失败、无命中都是 miss，回落 SQL），
     * `sql` = `ok`/`empty`/`error`/`skipped`（Meili 命中时不查 SQL）；`candidate_count` 是截断到 `$limit` 之前的候选数。
     *
     * @param list<string> $expandedTerms
     *
     * @return array{cards: list<array<string, mixed>>, candidate_count: int, sources: array{meili: string, sql: string}}
     */
    public function recall(string $query, array $expandedTerms, int $mid, int $limit, AiCatalogFilter $filter, bool $rerank): array
    {
        $diag     = ['meili' => 'miss', 'sql' => 'skipped'];
        $targets  = $mid === 0 ? [1, 2, 12] : [$mid];
        $fetch    = max($limit * 4, 24);
        $combined = [];
        foreach ($targets as $targetMid) {
            foreach ($this->rankedRowsForMid($targetMid, $query, $fetch, ['expanded_terms' => $expandedTerms], $filter, $rerank, $diag) as $row) {
                $row['_mid'] = $targetMid;
                $combined[]  = $row;
            }
        }
        usort($combined, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return $a['hits'] === $b['hits'] ? $b['id'] <=> $a['id'] : $b['hits'] <=> $a['hits'];
            }

            return $b['score'] <=> $a['score'];
        });

        $cards = [];
        foreach (array_slice($combined, 0, $limit) as $row) {
            $cards[] = $this->buildCard((int) $row['_mid'], $row);
        }

        return ['cards' => $cards, 'candidate_count' => count($combined), 'sources' => $diag];
    }

    /**
     * 站内匹配（来自 searchMeta['internal_resources']），与主卡片按标题/地址去重后返回，最多 12 条。
     *
     * @param array<string, mixed>             $searchMeta
     * @param array<int, array<string, mixed>> $cards
     *
     * @return list<array<string, string>>
     */
    private function buildInternalResults(array $searchMeta, array $cards): array
    {
        $items = is_array($searchMeta['internal_resources'] ?? null) ? $searchMeta['internal_resources'] : [];
        if ($items === []) {
            return [];
        }
        $cardTitles = [];
        $cardUrls   = [];
        foreach ($cards as $card) {
            $name = strtolower(trim((string) ($card['name'] ?? '')));
            if ($name !== '') {
                $cardTitles[$name] = 1;
            }
            $url = strtolower(trim((string) ($card['url'] ?? '')));
            if ($url !== '') {
                $cardUrls[$url] = 1;
            }
        }
        $out  = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $url   = trim((string) ($item['url'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $tl = strtolower($title);
            $ul = strtolower($url);
            if (isset($cardTitles[$tl]) || isset($cardUrls[$ul])) {
                continue;
            }
            $dedupe = 't:' . $tl . '|u:' . $ul;
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = 1;
            $out[]         = [
                'name'  => $title,
                'url'   => $url,
                'img'   => $this->aiSearch->imageUrl((string) ($item['pic'] ?? '')),
                'actor' => '',
                'type'  => (string) ($item['type'] ?? ''),
            ];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $searchMeta
     *
     * @return list<array<string, mixed>>
     */
    private function buildCards(string $question, int $mid, int $limit, array $searchMeta): array
    {
        $targets  = $mid === 0 ? [1, 2, 12] : [$mid];
        $fetch    = max($limit * 4, 24);
        $combined = [];
        foreach ($targets as $targetMid) {
            foreach ($this->rankedRowsForMid($targetMid, $question, $fetch, $searchMeta, new AiCatalogFilter()) as $row) {
                $row['_mid'] = $targetMid;
                $combined[]  = $row;
            }
        }
        usort($combined, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                if ($a['hits'] === $b['hits']) {
                    return $b['id'] <=> $a['id'];
                }

                return $b['hits'] <=> $a['hits'];
            }

            return $b['score'] <=> $a['score'];
        });

        $cards = [];
        foreach (array_slice($combined, 0, $limit) as $row) {
            $cards[] = $this->buildCard((int) $row['_mid'], $row);
        }

        return $cards;
    }

    /**
     * @param array<string, mixed>              $searchMeta
     * @param array{meili: string, sql: string} $diag       检索源状态（{@see recall()}），按引用回填
     *
     * @return list<array<string, mixed>>
     */
    private function rankedRowsForMid(int $mid, string $question, int $fetchLimit, array $searchMeta, AiCatalogFilter $filter, bool $rerank = true, array &$diag = ['meili' => 'miss', 'sql' => 'skipped']): array
    {
        $cat = AiChatCatalog::forMid($mid);
        if ($cat === null) {
            return [];
        }
        $queries = [$question];
        if (is_array($searchMeta['expanded_terms'] ?? null)) {
            $queries = array_merge($queries, $searchMeta['expanded_terms']);
        }
        $queries = array_slice(array_values(array_unique(array_filter(array_map(static fn ($q): string => trim((string) $q), $queries), static fn (string $q): bool => $q !== ''))), 0, 6);

        $rows = $this->rowsByMeili($mid, $cat, $queries, $fetchLimit, $filter);
        if ($rows !== null) {
            $diag['meili'] = 'hit';
        } else {
            $sqlOk = true;
            $rows  = $this->rowsBySql($cat, $queries, $fetchLimit, $filter, $sqlOk);
            if ($diag['sql'] !== 'ok') {
                $diag['sql'] = $rows !== [] ? 'ok' : ($sqlOk ? 'empty' : 'error');
            }
        }

        return $rerank ? $this->semanticRerank($question, $rows, $mid) : $rows;
    }

    /**
     * @param array{table: string, type: string, searchColumns: list<string>, actorSql: string} $cat
     * @param list<string>                                                                       $queries
     *
     * @return list<array<string, mixed>>|null 没有 Meilisearch 命中返回 null（调用方走 SQL 兜底）
     */
    private function rowsByMeili(int $mid, array $cat, array $queries, int $fetchLimit, AiCatalogFilter $filter): ?array
    {
        $idScore = [];
        foreach ($queries as $idx => $query) {
            $weight = max(0.35, 1.0 - ($idx * 0.18));
            $hit    = $this->meili->search($query, [$mid], max(16, $fetchLimit), 0, true);
            if ($hit === null || $hit['items'] === []) {
                continue;
            }
            foreach ($hit['items'] as $pos => $item) {
                $score = $weight * (1.2 - min(1.0, $pos * 0.04));
                $id    = $item['id'];
                if (!isset($idScore[$id]) || $score > $idScore[$id]) {
                    $idScore[$id] = $score;
                }
            }
        }
        if ($idScore === []) {
            return null;
        }

        $rows = $this->selectRows($cat, $filter)->whereIn($cat['table'] . '.id', array_keys($idScore))->select()->toArray();
        $out  = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($idScore[$id])) {
                continue;
            }
            $row['hits']  = (int) $row['hits'];
            $row['score'] = $idScore[$id] + min(log(1 + max(0, $row['hits'])), 10) * 0.06;
            $out[]        = $row;
        }
        if ($out === []) {
            return null;
        }

        return array_slice($this->sortRows($out), 0, $fetchLimit);
    }

    /**
     * @param array{table: string, type: string, searchColumns: list<string>, actorSql: string} $cat
     * @param list<string>                                                                       $queries
     *
     * @param bool $ok 有任一条查询出错时置为 false（全部出错且无结果 = 片库不可用）
     *
     * @return list<array<string, mixed>>
     */
    private function rowsBySql(array $cat, array $queries, int $fetchLimit, AiCatalogFilter $filter, bool &$ok = true): array
    {
        $bucket = [];
        $table  = $cat['table'];
        foreach ($queries as $idx => $query) {
            $weight = max(0.35, 1.0 - ($idx * 0.18));
            $like   = '%' . addcslashes($query, '%_\\') . '%';
            try {
                $rows = $this->selectRows($cat, $filter)
                    ->where(function ($q) use ($cat, $like, $table): void {
                        foreach ($cat['searchColumns'] as $col) {
                            $q->whereOr($table . '.' . $col, 'like', $like);
                        }
                        if ($table === 'vod') {
                            $q->whereOr('vod.id', 'in', static function ($sub) use ($like): void {
                                $sub->name('vod_person')->where('name', 'like', $like)->field('vod_id');
                            });
                        }
                    })
                    ->order($table . '.hits', 'desc')->order($table . '.id', 'desc')
                    ->limit(max(16, $fetchLimit))->select()->toArray();
            } catch (Throwable) {
                $ok = false;
                continue;
            }
            $q = strtolower($query);
            foreach ($rows as $row) {
                $id    = (int) $row['id'];
                $name  = strtolower((string) $row['name']);
                $en    = strtolower((string) $row['en']);
                $actor = strtolower((string) $row['actor']);
                $score = 0.0;
                if ($name === $q || $en === $q) {
                    $score += 2.4 * $weight;
                }
                if (str_contains($name, $q)) {
                    $score += 1.6 * $weight;
                }
                if ($en !== '' && str_contains($en, $q)) {
                    $score += 1.1 * $weight;
                }
                if ($actor !== '' && str_contains($actor, $q)) {
                    $score += 0.8 * $weight;
                }
                $hits = (int) $row['hits'];
                $score += min(log(1 + max(0, $hits)), 10) * 0.06;

                if (!isset($bucket[$id])) {
                    $row['hits']  = $hits;
                    $row['score'] = $score;
                    $bucket[$id]  = $row;
                    continue;
                }
                $bucket[$id]['score'] = max((float) $bucket[$id]['score'], $score);
            }
        }

        return array_slice($this->sortRows(array_values($bucket)), 0, max(1, $fetchLimit));
    }

    /**
     * @param array{table: string, type: string, searchColumns: list<string>, actorSql: string} $cat
     */
    private function selectRows(array $cat, AiCatalogFilter $filter): \think\db\Query
    {
        $table = $cat['table'];
        /** @var \think\db\Query $query */
        $query = Db::name($table);

        $query
            ->field([$table . '.id' => 'id', $table . '.name' => 'name', $table . '.en' => 'en', $table . '.pic' => 'pic', $table . '.hits' => 'hits'])
            ->fieldRaw(
                $cat['actorSql'] . ' AS actor, '
                . $table . '.type_id AS type_id, '
                . $table . '.updated_at AS updated_at'
                . ($table === 'vod' ? ', vod.year AS year' : '')
            )
            ->where($table . '.status', 1)->whereNull($table . '.recycled_at');
        $filter->apply($query, $table);

        return $query;
    }

    /**
     * 分数降序，同分热度降序，再 id 降序。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            $sa = (float) $a['score'];
            $sb = (float) $b['score'];
            if ($sa === $sb) {
                $ha = (int) $a['hits'];
                $hb = (int) $b['hits'];
                if ($ha === $hb) {
                    return (int) $b['id'] <=> (int) $a['id'];
                }

                return $hb <=> $ha;
            }

            return $sb > $sa ? 1 : -1;
        });

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function semanticRerank(string $question, array $rows, int $mid): array
    {
        /** @var list<array<string, mixed>> $ranked */
        $ranked = $this->rerank->rerank(
            $question,
            $rows,
            static fn (array $row): string => implode(' | ', array_filter([
                (string) ($row['name'] ?? ''),
                (string) ($row['en'] ?? ''),
                (string) ($row['actor'] ?? ''),
                isset($row['hits']) ? 'hits:' . (int) $row['hits'] : '',
                'mid:' . $mid,
            ])),
            static fn (array $row): float => (float) ($row['score'] ?? 0),
            static fn (array $a, array $b): int => (int) ($b['hits'] ?? 0) <=> (int) ($a['hits'] ?? 0),
            'score',
        );

        return $ranked;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function buildCard(int $mid, array $row): array
    {
        $cat = AiChatCatalog::forMid($mid);

        return [
            'id'    => (int) $row['id'],
            'mid'   => $mid,
            'name'  => (string) ($row['name'] ?? ''),
            'actor' => trim((string) ($row['actor'] ?? '')),
            'img'   => $this->aiSearch->imageUrl((string) ($row['pic'] ?? '')),
            'url'   => $cat === null ? '' : $this->aiSearch->detailUrl($cat['type'], (int) $row['id']),
            // 「最新」排序依据：前端按 year 降序、同分再看 updated_at（见 ai-chat.js / app.js）
            'year'       => (int) ($row['year'] ?? 0),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'hits'       => (int) ($row['hits'] ?? 0),
            'type_id'    => (int) ($row['type_id'] ?? 0),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $cards
     * @param array<string, mixed>             $searchMeta
     * @param array<int, array<string, mixed>> $aiSearchResults
     * @param array<int, array<string, mixed>> $externalFederated
     */
    private function buildContent(string $question, array $cards, array $searchMeta, array $aiSearchResults, array $externalFederated, string $lang): string
    {
        $overview  = $this->requestKeywordOverviewReply($question, $lang);
        $resources = $this->buildResourcesNarrativeBlock($cards, $searchMeta, $aiSearchResults, $externalFederated, $lang);
        $parts     = [];
        if (trim($overview) !== '') {
            $parts[] = trim($overview);
        }
        if (trim($resources) !== '') {
            $parts[] = trim($resources);
        }

        return implode("\n\n", $parts);
    }

    /**
     * 概述之后：站内相关内容（前 5 条，带演员括注，另附扩展检索词）+ 外部/AI 条目的标题与摘要。
     *
     * @param array<int, array<string, mixed>> $cards
     * @param array<string, mixed>             $searchMeta
     * @param array<int, array<string, mixed>> $aiSearchResults
     * @param array<int, array<string, mixed>> $externalFederated
     */
    private function buildResourcesNarrativeBlock(array $cards, array $searchMeta, array $aiSearchResults, array $externalFederated, string $lang): string
    {
        $chunks = [];
        if ($cards !== []) {
            $lines = [];
            foreach (array_slice($cards, 0, 5) as $idx => $card) {
                $extra   = $card['actor'] !== '' ? '(' . $card['actor'] . ')' : '';
                $lines[] = ($idx + 1) . '. ' . $card['name'] . $extra;
            }
            if (!empty($searchMeta['expanded_terms']) && is_array($searchMeta['expanded_terms'])) {
                $lines[] = '';
                $terms   = array_slice($searchMeta['expanded_terms'], 0, 4);
                $lines[] = in_array($lang, self::ZH_LANGS, true)
                    ? '扩展检索词：' . implode('、', $terms) . '。'
                    : 'Expanded terms: ' . implode(', ', $terms) . '.';
            }
            $header   = in_array($lang, self::ZH_LANGS, true) ? '站内相关内容：' : 'Related on this site:';
            $chunks[] = $header . "\n" . implode("\n", $lines);
        }
        $extText = $this->buildExternalOnlyDescriptionContent($this->mergeExternalStyleRows($externalFederated, $aiSearchResults));
        if ($extText !== '') {
            $header2  = in_array($lang, self::ZH_LANGS, true) ? '更多参考与说明：' : 'More references and descriptions:';
            $chunks[] = $header2 . "\n\n" . $extText;
        }

        return implode("\n\n", $chunks);
    }

    /**
     * 外部联合与 AI 参考合并：按地址（无地址按标题）去重。
     *
     * @param array<int, array<string, mixed>> $externalFederated
     * @param array<int, array<string, mixed>> $aiSearchResults
     *
     * @return list<array<string, mixed>>
     */
    private function mergeExternalStyleRows(array $externalFederated, array $aiSearchResults): array
    {
        $out  = [];
        $seen = [];
        foreach ([$externalFederated, $aiSearchResults] as $list) {
            foreach ($list as $row) {
                $url = strtolower(trim((string) ($row['url'] ?? '')));
                if ($url === '') {
                    $title = strtolower(trim((string) ($row['title'] ?? '')));
                    if ($title === '') {
                        continue;
                    }
                    $key = 't:' . $title;
                } else {
                    $key = 'u:' . $url;
                }
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = 1;
                $out[]      = $row;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function buildExternalOnlyDescriptionContent(array $rows): string
    {
        $lines = [];
        foreach (array_slice($rows, 0, 5) as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $snippet = trim(strip_tags((string) ($item['snippet'] ?? '')));
            if (mb_strlen($snippet) > 220) {
                $snippet = mb_substr($snippet, 0, 217) . '…';
            }
            $lines[] = $snippet !== '' ? $title . "\n" . $snippet : $title;
        }

        return implode("\n\n", $lines);
    }

    /**
     * 补充解读：没有卡片不调用；有卡片时用前 5 个标题与扩展词（前 4 个）让模型写 2-3 句解读加 1 句筛选方向。
     *
     * @param array<int, array<string, mixed>> $cards
     * @param array<string, mixed>             $searchMeta
     */
    private function buildEnrichedAnswer(string $question, array $cards, string $module, array $searchMeta, string $lang): string
    {
        if ($cards === []) {
            return '';
        }
        $titles   = array_map(static fn (array $card): string => (string) $card['name'], array_slice($cards, 0, 5));
        $expanded = is_array($searchMeta['expanded_terms'] ?? null) ? array_slice($searchMeta['expanded_terms'], 0, 4) : [];

        if (in_array($lang, self::ZH_LANGS, true)) {
            $prompt = "用户问题：{$question}\n"
                . '当前结果标题：' . implode('、', $titles) . "\n"
                . "模块：{$module}\n"
                . '扩展词：' . ($expanded === [] ? '无' : implode('、', $expanded)) . "\n"
                . '请用中文输出：'
                . '1）2-3句对以上结果的补充解读；'
                . '2）1句推荐继续筛选方向（如题材/演员/年份）；'
                . '3）语言简洁，避免编造不存在的剧情细节。';
        } else {
            $prompt = "User query: {$question}\n"
                . 'Current result titles: ' . implode(', ', $titles) . "\n"
                . "Module: {$module}\n"
                . 'Expanded terms: ' . ($expanded === [] ? 'none' : implode(', ', $expanded)) . "\n"
                . 'Please respond in ' . $this->languageLabel($lang) . " with:\n"
                . "1) 2-3 concise sentences with extra interpretation;\n"
                . "2) 1 sentence suggesting next filtering direction (genre/cast/year);\n"
                . '3) avoid fabricating unavailable plot details.';
        }

        return $this->llm->chat([
            ['role' => 'system', 'content' => 'You are a helpful assistant for a movie/content website. Reply in concise ' . $this->languageLabel($lang) . '.'],
            ['role' => 'user', 'content' => $prompt],
        ], 0.6);
    }

    /** 关键词概述：它通常指什么（120 字内，不提数据库/站内站外）。 */
    private function requestKeywordOverviewReply(string $keyword, string $lang): string
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return '';
        }
        if (in_array($lang, self::ZH_LANGS, true)) {
            $system = '你是影视与文娱内容的助理，只用简体中文作答。';
            $user   = "用户输入的关键词或短语：「{$keyword}」\n"
                . "请用 2～4 句简短说明：它通常指什么、常见于什么语境（类型或含义层面即可）。\n"
                . '要求：语气自然；不要提到数据库、站内、站外、是否搜到结果或链接；不要编造具体未经验证的剧情细节；总字数约 120 字以内。';
        } else {
            $system = 'You help visitors of an entertainment/media site. Reply only in ' . $this->languageLabel($lang) . '.';
            $user   = "Keyword or phrase: \"{$keyword}\"\n"
                . "Write 2–4 short sentences: what it usually refers to and in what context (genre/meaning level is enough).\n"
                . 'Rules: natural tone; do not mention databases, on-site/off-site search, whether anything was found, or links; '
                . 'do not invent specific unverified plot facts; about 120 words or fewer.';
        }

        return $this->llm->chat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], 0.45);
    }

    /**
     * 站内链接（前 5 个卡片）+ 站外链接，按地址去重，最多 12 条。
     *
     * @param array<int, array<string, mixed>> $cards
     * @param array<string, mixed>             $searchMeta
     * @param array<int, array<string, mixed>> $aiSearchResults
     * @param array<int, array<string, mixed>> $externalFederated
     * @param array<int, array<string, mixed>> $catalogLinks
     *
     * @return list<array<string, mixed>>
     */
    private function buildRelatedLinks(array $cards, array $searchMeta, array $aiSearchResults, array $externalFederated, string $lang, array $catalogLinks): array
    {
        $links = [];
        foreach (array_slice($cards, 0, 5) as $card) {
            if (empty($card['url'])) {
                continue;
            }
            $links[] = ['title' => $card['name'], 'url' => $card['url'], 'source' => 'site'];
        }
        if (!empty($searchMeta['external_resources']) && is_array($searchMeta['external_resources'])) {
            foreach ($searchMeta['external_resources'] as $item) {
                if (empty($item['url']) || empty($item['title']) || $this->isLegacyGoogleSiteSearchExternalLink($item)) {
                    continue;
                }
                $links[] = ['title' => (string) $item['title'], 'url' => (string) $item['url'], 'source' => 'external'];
            }
        }
        foreach ([[$aiSearchResults, 'openai'], [$externalFederated, '']] as [$list, $defaultProvider]) {
            foreach ($list as $item) {
                if (empty($item['url']) || empty($item['title'])) {
                    continue;
                }
                $links[] = [
                    'title'          => (string) $item['title'],
                    'url'            => (string) $item['url'],
                    'source'         => 'external',
                    'img'            => (string) ($item['img'] ?? ''),
                    'snippet'        => $this->enrichExternalSnippet($item),
                    'provider'       => (string) ($item['provider'] ?? $defaultProvider),
                    'source_type'    => (string) ($item['source_type'] ?? ''),
                    'resource_links' => $this->normalizeResourceLinks(is_array($item['resource_links'] ?? null) ? $item['resource_links'] : [], $lang),
                ];
            }
        }
        foreach ($catalogLinks as $item) {
            if (empty($item['url']) || empty($item['title'])) {
                continue;
            }
            $links[] = [
                'title'          => (string) $item['title'],
                'url'            => (string) $item['url'],
                'source'         => 'external',
                'img'            => '',
                'snippet'        => $this->enrichExternalSnippet($item),
                'provider'       => (string) ($item['provider'] ?? ''),
                'source_type'    => 'catalog',
                'resource_links' => [],
            ];
        }

        $seen = [];
        $out  = [];
        foreach ($links as $item) {
            $key = strtolower(trim((string) $item['url']));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = 1;
            $out[]      = $item;
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /**
     * 旧 `AiSearch` 的 Google `site:` 搜索链接（标题形如 `Search "x" on domain`）在对话里没有价值，不进相关链接。
     *
     * @param array<string, mixed> $item
     */
    private function isLegacyGoogleSiteSearchExternalLink(array $item): bool
    {
        $title = trim((string) ($item['title'] ?? ''));
        $url   = trim((string) ($item['url'] ?? ''));
        if ($title !== '' && preg_match('/^search\s+".*"\s+on\s+\S+/iu', $title) === 1) {
            return true;
        }

        return $url !== '' && stripos($url, 'google.') !== false && str_contains($url, '/search')
                           && (stripos($url, 'site%3a') !== false);
    }

    /**
     * 站外链接都要有一句说明：先用摘要（去标签，≤420 字），没有就用「来源 · 主机名」。
     *
     * @param array<string, mixed> $item
     */
    private function enrichExternalSnippet(array $item): string
    {
        $snippet = trim(strip_tags((string) ($item['snippet'] ?? '')));
        if ($snippet !== '') {
            return $this->truncate($snippet, 420);
        }
        $url  = trim((string) ($item['url'] ?? ''));
        $host = $url !== '' ? (string) parse_url($url, PHP_URL_HOST) : '';
        $prov = trim((string) ($item['provider'] ?? ''));
        if ($host !== '' && $prov !== '') {
            return $this->truncate($prov . ' · ' . $host, 420);
        }

        return $host;
    }

    private function truncate(string $text, int $max): string
    {
        return $text === '' || mb_strlen($text) <= $max ? $text : mb_substr($text, 0, max(1, $max - 1)) . '…';
    }

    /**
     * 资源链接标题本地化（详情/链接/移动端/分享页 ⇄ Detail/Link），最多 4 个。
     *
     * @param array<int, mixed> $links
     *
     * @return list<array{title: string, url: string}>
     */
    private function normalizeResourceLinks(array $links, string $lang): array
    {
        $out = [];
        foreach ($links as $link) {
            if (!is_array($link) || empty($link['url'])) {
                continue;
            }
            $title = trim((string) ($link['title'] ?? ''));
            $lower = strtolower($title);
            if (in_array($lang, self::ZH_LANGS, true)) {
                $title = match ($lower) {
                    'detail' => '详情',
                    'link'   => '链接',
                    'mobile' => '移动端',
                    'share'  => '分享页',
                    default  => $title,
                };
            } else {
                $title = match ($title) {
                    '详情'  => 'Detail',
                    '链接'  => 'Link',
                    default => $title,
                };
            }
            $out[] = ['title' => $title, 'url' => (string) $link['url']];
            if (count($out) >= 4) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $externalFederated
     * @param array<int, array<string, mixed>> $aiSearchResults
     *
     * @return list<array<string, string>>
     */
    private function buildExternalCards(array $externalFederated, array $aiSearchResults): array
    {
        $seen = [];
        $out  = [];
        foreach (array_merge($externalFederated, $aiSearchResults) as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $url   = trim((string) ($item['url'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $key = strtolower($url);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = 1;
            $out[]      = ['name' => $title, 'url' => $url, 'img' => (string) ($item['img'] ?? ''), 'actor' => '', 'snippet' => (string) ($item['snippet'] ?? '')];
            if (count($out) >= 8) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $cards
     *
     * @return list<string>
     */
    private function buildSuggestions(string $question, array $cards, string $module, string $lang): array
    {
        $suggestions = [];
        if (!empty($cards[0]['name'])) {
            if (in_array($lang, self::ZH_LANGS, true)) {
                $suggestions[] = '推荐更多类似《' . $cards[0]['name'] . '》的内容';
                $suggestions[] = '《' . $cards[0]['name'] . '》还有哪些相关作品？';
            } else {
                $suggestions[] = 'Recommend more content like ' . $cards[0]['name'];
                $suggestions[] = 'What other works are related to ' . $cards[0]['name'] . '?';
            }
        }
        $suggestions[] = (in_array($lang, self::ZH_LANGS, true) ? '继续搜索：' : 'Continue searching: ') . $question . ' ' . $this->buildTag($module);

        return array_values(array_unique($suggestions));
    }

    /**
     * 让模型返回最多 `external_max_links`（1..6）条站外参考（JSON）；URL 必须是 http/https，图片地址不合法就丢图，资源链接最多 4 个。
     *
     * @param array<int, array<string, mixed>> $cards
     *
     * @return list<array<string, mixed>>
     */
    private function requestAiSearchResults(string $question, string $module, array $cards, string $lang): array
    {
        if (!$this->llm->configured()) {
            return [];
        }
        $cfg      = $this->configService->get('ai_search');
        $maxLinks = max(1, min(6, (int) $cfg['external_max_links']));

        $seedTitles = [];
        foreach (array_slice($cards, 0, 3) as $card) {
            if (!empty($card['name'])) {
                $seedTitles[] = (string) $card['name'];
            }
        }
        $domainHint = implode(',', (array) $cfg['external_domains']);
        $userPrompt = "User query: {$question}\n"
            . "CMS module: {$module}\n"
            . 'Top CMS seed titles: ' . ($seedTitles === [] ? 'N/A' : implode(', ', $seedTitles)) . "\n"
            . 'Preferred domains: ' . ($domainHint === '' ? 'N/A' : $domainHint) . "\n"
            . 'Output language for title/snippet: ' . $this->languageLabel($lang) . "\n"
            . "Task:\n"
            . "1) Return up to {$maxLinks} high-quality references most relevant to the query.\n"
            . "2) Prioritize authoritative entertainment sources (official pages, Wikipedia, IMDb, major media).\n"
            . "3) Prefer links that help users decide what to watch/read (synopsis, cast, reviews, release context).\n"
            . "4) Keep results diverse; avoid near-duplicate pages from same path.\n"
            . "5) If Preferred domains are provided, prefer them when quality is comparable.\n"
            . "6) Do not invent URLs. Only return likely real pages.\n"
            . '7) Snippet should be concise and actionable (<= 140 chars).';

        $content = $this->llm->chat([
            [
                'role'    => 'system',
                'content' => 'Return strict JSON only. Schema: {"results":[{"title":"...","url":"https://...","snippet":"...","image":"https://...","source_type":"official|wiki|database|news|review","resource_links":[{"title":"...","url":"https://..."}]}]}. '
                    . 'Rules: '
                    . '(a) Must return valid absolute http/https URLs only. '
                    . '(b) No markdown, no explanations outside JSON. '
                    . '(c) No duplicate URLs. '
                    . '(d) Prefer high-trust sources and query relevance. '
                    . '(e) Keep snippet short, factual, and useful.',
            ],
            ['role' => 'user', 'content' => $userPrompt],
        ], 0.2, true);
        if ($content === '') {
            return [];
        }
        $parsed = json_decode($content, true);
        if (!is_array($parsed) || empty($parsed['results']) || !is_array($parsed['results'])) {
            return [];
        }

        $out  = [];
        $seen = [];
        foreach ($parsed['results'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title   = trim((string) ($item['title'] ?? ''));
            $url     = trim((string) ($item['url'] ?? ''));
            $snippet = trim((string) ($item['snippet'] ?? ''));
            $img     = trim((string) ($item['image'] ?? ''));
            if ($title === '' || $url === '' || !$this->isValidHttpUrl($url) || isset($seen[strtolower($url)])) {
                continue;
            }
            $seen[strtolower($url)] = 1;
            if ($img !== '' && !$this->isValidHttpUrl($img)) {
                $img = '';
            }
            $resourceLinks = [];
            if (!empty($item['resource_links']) && is_array($item['resource_links'])) {
                foreach ($item['resource_links'] as $link) {
                    if (!is_array($link) || empty($link['url']) || empty($link['title'])) {
                        continue;
                    }
                    $linkUrl = trim((string) $link['url']);
                    if (!$this->isValidHttpUrl($linkUrl)) {
                        continue;
                    }
                    $resourceLinks[] = ['title' => trim((string) $link['title']), 'url' => $linkUrl];
                    if (count($resourceLinks) >= 4) {
                        break;
                    }
                }
            }
            $out[] = [
                'title'          => $title,
                'url'            => $url,
                'snippet'        => $snippet,
                'img'            => $img,
                'source'         => 'external',
                'provider'       => 'openai',
                'source_type'    => (string) ($item['source_type'] ?? ''),
                'resource_links' => $resourceLinks,
            ];
            if (count($out) >= $maxLinks) {
                break;
            }
        }

        return $out;
    }

    /**
     * `response_language` 不是 `auto` 就用它；`auto` 时问题里有汉字用中文，否则英文。
     */
    private function resolveResponseLanguage(string $question): string
    {
        $lang = strtolower(trim((string) $this->configService->get('ai_search')['response_language']));
        if (!in_array($lang, ['auto', 'zh', 'en', 'ja', 'ko', 'fr', 'es', 'de', 'pt'], true)) {
            $lang = 'auto';
        }
        if ($lang !== 'auto') {
            return $lang;
        }

        return preg_match('/[\x{4e00}-\x{9fff}]/u', $question) === 1 ? 'zh' : 'en';
    }

    private function languageLabel(string $code): string
    {
        return [
            'zh' => 'Chinese', 'en' => 'English', 'ja' => 'Japanese', 'ko' => 'Korean',
            'fr' => 'French', 'es' => 'Spanish', 'de' => 'German', 'pt' => 'Portuguese',
        ][$code] ?? 'English';
    }

    private function isValidHttpUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return $scheme === 'http' || $scheme === 'https';
    }

    private function buildTag(string $module): string
    {
        $module = strtolower($module);
        if ($module === 'plot') {
            $module = 'vod';
        }
        if (!in_array($module, ['mixed', 'vod', 'art', 'topic', 'actor', 'role', 'website', 'manga'], true)) {
            $module = 'default';
        }

        return lang('ai_chat.tag_' . $module);
    }
}
