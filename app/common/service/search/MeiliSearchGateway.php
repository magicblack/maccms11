<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ConfigService;
use app\common\util\ChineseVariants;
use think\db\Query;
use think\facade\Log;
use Throwable;

/**
 * 阶段 5D-2「查询接入与降级」计划：`SearchService` 的 Meili 查询编排——
 * 是否该走 Meili（`enabled`/`search_only_wd`/熔断三道判断）、真的失败时
 * 怎么记账（日志 + 熔断计数），全部收在本类内部，`SearchService` 只管
 * 「调用本类，`null` 就走 MySQL」，不需要自己 try/catch（同 `MeiliSyncService`
 * 的既有分工：失败隔离收在写路径的服务类里，查询路径收在本类里）。
 *
 * **失败隔离承诺**（同 `MeiliSyncService` docblock）：本类 `search()`
 * 永远不抛出——配置读取、熔断读写、HTTP 请求，任何一步失败都在本类内
 * catch 掉并记 `Log::record(..., 'error')`（v10 `catch (\Throwable $e) {}`
 * 吞异常不记日志是反面教材，这里不重复），返回 `null` 交调用方回退 MySQL。
 * 熔断计数更新本身失败（Valkey 不可用）单独兜底一层，不能因为"记这次失败"
 * 这个动作本身失败，就让"回退 MySQL"这个更重要的效果也跟着失败。
 *
 * **只取 id/mid**：请求体 `attributesToRetrieve` 固定 `['mid', 'rid']`，
 * 不取其余字段——完整数据仍然回 MySQL 查（`SearchService::fetchRowsForPage()`
 * 的 `status=1 AND recycled_at IS NULL` 过滤同时充当"二次校验发布状态"，
 * 防索引滞后，v10 `MeilisearchListBridge.php:1199-1247` 的正确做法在 v11
 * 里就是复用这同一段既有代码，不必另写一遍）。
 */
final class MeiliSearchGateway
{
    /** 与 `type` 分类表同源的模块 mid：vod=1 art=2 manga=12（v10 只有 Vod/Art/Manga/Type 四个 model 有 popedom_filter，actor/website 不过滤）。 */
    private const TYPED_MIDS = [1, 2, 12];

    /** 列表召回上限：Meili 默认 `pagination.maxTotalHits`。 */
    public const RECALL_LIMIT = 1000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly MeiliClient $client,
        private readonly MeiliIndexNaming $indexNaming,
        private readonly MeiliBreaker $breaker,
    ) {
    }

    /**
     * @param array<int, int> $mids 允许搜索的 mid 白名单（`SearchService`
     *                              已按 `module` 参数收窄好），拼进 `filter`
     *                              表达式——单索引装 7 种内容，不带这层过滤
     *                              会搜到别的内容类型
     * @param bool $pureKeywordQuery 调用方（`SearchService`）判定的「这次
     *                                请求是否是纯关键词搜索」，`search_only_wd`
     *                                =true 时只有这类请求才走 Meili
     *
     * @param array<int, int> $excludeTypeIds 要隐藏的分类 id；
     *                                        只作用于 vod/art/manga（mid 1/2/12，分类表同源），其它模块不受影响
     *
     * @return array{items: array<int, array{mid: int, id: int}>, total: int}|null
     *               `null` 表示不走 Meili（未开启/非纯关键词/熔断中）或
     *               本次请求失败，两种情况调用方处理方式相同——回退 MySQL
     */
    public function search(string $wd, array $mids, int $limit, int $offset, bool $pureKeywordQuery, array $excludeTypeIds = []): ?array
    {
        try {
            $config = $this->configService->get('meili');

            if (!(bool) $config['enabled']) {
                return null;
            }
            if ((bool) $config['search_only_wd'] && !$pureKeywordQuery) {
                return null;
            }
            if ($this->breaker->isOpen()) {
                Log::record('meili 熔断中，本次查询直接回退 MySQL', 'notice');

                return null;
            }

            $uid = $this->indexNaming->contentIndexUid();

            $response = $this->client->search($uid, [
                'q'                    => $wd,
                'filter'               => $this->buildFilter($mids, $excludeTypeIds),
                'limit'                => $limit,
                'offset'               => $offset,
                'attributesToRetrieve' => ['mid', 'rid'],
            ]);

            $mapped = $this->mapResponse($response);

            $this->safeRecordSuccess();

            return $mapped;
        } catch (Throwable $e) {
            Log::record(
                sprintf('meili 查询失败 wd=%s mids=%s: %s', $wd, implode(',', $mids), $e->getMessage()),
                'error',
            );

            $this->safeRecordFailure();

            return null;
        }
    }

    /**
     * （v10 `MeilisearchListBridge::applyFor*()`）：七个模块的列表页带 `wd` 时用 Meili 召回 id，其余条件、排序、
     * 分页仍在 MySQL（调用方用 `id IN (召回)` 替换关键词 LIKE）。不走 Meili（返回 `null`，调用方回退 LIKE）的情形：
     * 未开启、熔断中、`search_only_wd=1` 且带文本筛选（v10 各模块的 name/tag/class/actor/director），或请求失败。
     * `$terms` 是可以下推的文本筛选（Meili 文档字段 `tags`/`classes`/`actors`/`directors` => 取值，任一相等即命中），
     * 拼进 filter 收窄召回；MySQL 侧仍保留原条件。召回上限 {@see RECALL_LIMIT}（Meili 默认 `maxTotalHits`）。
     *
     * @param array<string, array<int, string>> $terms
     *
     * @return array<int, int>|null
     */
    public function recall(int $mid, string $wd, array $terms, bool $hasTextFilter): ?array
    {
        try {
            $config = $this->configService->get('meili');
            if (!(bool) $config['enabled'] || ((bool) $config['search_only_wd'] && $hasTextFilter)) {
                return null;
            }
            if ($this->breaker->isOpen()) {
                return null;
            }

            $filter = ["mid = {$mid}"];
            foreach ($terms as $attribute => $values) {
                if ($values === []) {
                    continue;
                }
                $quoted   = array_map(static fn (string $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE), $values);
                $filter[] = $attribute . ' IN [' . implode(', ', $quoted) . ']';
            }

            $response = $this->client->search($this->indexNaming->contentIndexUid(), [
                'q'                    => $wd,
                'filter'               => implode(' AND ', $filter),
                'limit'                => self::RECALL_LIMIT,
                'attributesToRetrieve' => ['rid'],
            ]);
            $this->safeRecordSuccess();

            $ids = [];
            foreach (is_array($response['hits'] ?? null) ? $response['hits'] : [] as $hit) {
                if (is_array($hit) && isset($hit['rid'])) {
                    $ids[] = (int) $hit['rid'];
                }
            }

            return $ids;
        } catch (Throwable $e) {
            Log::record(sprintf('meili 列表召回失败 mid=%d wd=%s: %s', $mid, $wd, $e->getMessage()), 'error');
            $this->safeRecordFailure();

            return null;
        }
    }

    /**
     * 列表页的 `wd` 条件：{@see recall()} 成功时用 `id IN (召回)`，否则回退原来的繁简变体 LIKE
     * （`ChineseVariants::likeCondition()`，）。
     *
     * @param array<int, string>                $likeColumns
     * @param array<string, array<int, string>> $terms
     */
    public function applyListKeyword(Query $query, int $mid, string $wd, array $likeColumns, array $terms, bool $hasTextFilter): void
    {
        $ids = $this->recall($mid, $wd, $terms, $hasTextFilter);
        if ($ids !== null) {
            $query->whereIn('id', $ids === [] ? [0] : $ids);

            return;
        }

        [$sql, $binds] = ChineseVariants::likeCondition($likeColumns, $wd);
        $query->whereRaw($sql, $binds);
    }

    /**
     * @param array<int, int> $mids
     * @param array<int, int> $excludeTypeIds
     */
    private function buildFilter(array $mids, array $excludeTypeIds): string
    {
        $filter = implode(' OR ', array_map(static fn (int $mid): string => "mid = {$mid}", $mids));
        if ($excludeTypeIds === []) {
            return $filter;
        }

        $typed = array_values(array_intersect($mids, self::TYPED_MIDS));
        if ($typed === []) {
            return $filter;
        }
        $typedExpr = implode(' OR ', array_map(static fn (int $mid): string => "mid = {$mid}", $typed));
        $ids       = implode(', ', array_map('intval', $excludeTypeIds));

        return "({$filter}) AND NOT (({$typedExpr}) AND type_id IN [{$ids}])";
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array{items: array<int, array{mid: int, id: int}>, total: int}
     */
    private function mapResponse(array $response): array
    {
        $hits = is_array($response['hits'] ?? null) ? $response['hits'] : [];

        $items = [];
        foreach ($hits as $hit) {
            if (is_array($hit) && isset($hit['mid'], $hit['rid'])) {
                $items[] = ['mid' => (int) $hit['mid'], 'id' => (int) $hit['rid']];
            }
        }

        $total = (int) ($response['estimatedTotalHits'] ?? count($items));

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 查询本身已经成功，不能让"重置熔断计数"这个记账动作的失败连累到
     * 已经拿到手的正确结果——单独 catch，只记日志。
     */
    private function safeRecordSuccess(): void
    {
        try {
            $this->breaker->recordSuccess();
        } catch (Throwable $e) {
            Log::record(sprintf('meili 熔断计数重置失败（Valkey 不可用）：%s', $e->getMessage()), 'error');
        }
    }

    private function safeRecordFailure(): void
    {
        try {
            if ($this->breaker->recordFailure()) {
                Log::record('meili 熔断开启：连续失败已达到阈值，冷却期内查询直接回退 MySQL', 'error');
            }
        } catch (Throwable $e) {
            Log::record(sprintf('meili 熔断计数更新失败（Valkey 不可用）：%s', $e->getMessage()), 'error');
        }
    }
}
