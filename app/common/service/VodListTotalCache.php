<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\SingleFlight;
use app\common\util\CacheKey;
use app\common\util\ContentListOrder;
use think\db\Query;

/**
 * ：公开影片列表「普通分类」的 total 独立缓存（跨页、跨纯排序复用）。
 *
 * ## 为什么单独缓存 total
 *
 * `VodPublicService::list()` 只在第 1～10 页缓存整份结果（`MAX_CACHED_PAGE`），深页每次请求都要跑一次
 * `think_count`：同一个分类的 total 与页码、排序都无关，第 11 页、第 12 页、同一个深页再来一次，
 * 每次都统计同一集合。这里把 total 从整页缓存里拆出来单独放一份，键里**不含页码**，
 * 也不含排序（纯换排序不改变计数集合），所以深页能命中、换排序也能命中。
 *
 * 只缓存 total、不缓存深页列表：分页 `SELECT` 仍回源（issue 明确要求「若本次仅缓存深页 total，
 * 交付须明确列表仍查询」）。深页整页缓存会让键数量随「筛选组合 × 页码」无限增长，
 * 本 PR 不做，`MAX_CACHED_PAGE` 保持 10。
 *
 * ## 只开在「普通分类」上
 *
 * 带 `type_id` 且没有复杂筛选（`wd`/`tag`/`class`/`actor`/`director`/`ids`/`tid`/`isend`/`like:name`）
 * 才启用——这些筛选走 Meili 召回、`EXISTS` 子查询或额外的集合收窄，保持原 `count()` fallback
 * （issue「随机窗口/复杂搜索/关系查询保持原 fallback」）。`rnd` 更完全不进来：随机窗口会
 * `ContentListRandom::narrow()` 收窄查询集合，total 不可跨请求复用。
 *
 * ## 计数方式
 *
 * `type_id = ? OR type_id_1 = ?` 的计数在优化器上扫几万行（issue 正文的 EXPLAIN）。排序列是
 * `hits`/`hits_month`/`hits_week`/`updated_at` 时改走 {@see VodTypeListQuery::page()}：它按
 * 「子分类段 / 父分类段」两条互斥 COUNT 各走自己的复合索引，
 * `window = 0` 时只发这两条 COUNT、一条取行 SQL 都不发。其余排序仍用原 OR 计数——
 * 一次逻辑计数是 1 条还是 2 条 SQL 不影响语义（issue 验收 3 允许）。
 *
 * ## 失效、TTL 与降级
 *
 * - 开关 `page_cache.core_enabled` 与时长都走 {@see DataCache}；TTL 再按
 *   `min(600, data_ttl_seconds)` 收口（`DataCache::VOD_PUBLIC_MAX_TTL_SECONDS`，：
 *   采集入库不 bump 影片域，缓存最多晚 10 分钟）。后台保存/下架/回收仍 `bumpDomain('vod')` 立即失效。
 * - key 挂 `vod` 域版本，并把 `config`/`type` 域版本一起拼进去：分类被禁用、`popedom_filter`
 *   配置变化都会换键（与 `PageBuilderMacBridge::cachedVodList()` 同口径）。
 * - 0 结果存 `['total' => 0]` 数组，`null` 只表示未命中——空分类不会每次都重算。
 * - 未命中单飞复用 {@see SingleFlight}：赢家查库写缓存，等待方 `getFresh()`（绕 L0 请求内备忘）
 *   读赢家结果，锁消失仍无缓存或等满 5 秒就自己算一次；Valkey 不可用时直接算，不白等。
 */
final class VodListTotalCache
{
    /** 单飞锁的兜底 TTL（秒）：正常路径靠 `release()`，这个值只兜住进程被杀/致命错误。 */
    private const LOCK_TTL_SECONDS = 10;

    /** 命中判据用数组而不是裸 int：`null` 必须只表示「未命中」。 */
    private const TOTAL_KEY = 'total';

    /**
     * 让 total 退出缓存的复合筛选键（见类文档）。
     *
     * `ids`/`tid`/`isend` 只要出现就是一次真实筛选（`ids` 甚至可能是空数组 = 一个合法 id 都没有），
     * 按「键存在」判定；其余键在 `VodPublicService::normalizeFilters()` 里**总会被写进 `$filters`**
     * （`class`/`tag` 没有就是 `null`），必须按值判定，否则普通分类会被误判成复杂筛选。
     *
     * @var array<int, string>
     */
    private const COMPLEX_PRESENCE_KEYS = ['ids', 'tid', 'isend'];

    /** @var array<int, string> */
    private const COMPLEX_VALUE_KEYS = ['wd', 'tag', 'class', 'actor', 'director', 'like:name'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly SingleFlight $singleFlight,
    ) {
    }

    /**
     * 这组筛选能不能用 total 缓存（见类文档「只开在普通分类上」）。
     *
     * @param array<string, mixed> $filters `VodPublicService::normalizeFilters()` 的输出
     */
    public function cacheable(array $filters): bool
    {
        if (!array_key_exists('type_id', $filters) || (int) $filters['type_id'] <= 0) {
            return false;
        }
        if (($filters['order'] ?? '') === ContentListOrder::RANDOM) {
            return false;
        }

        foreach (self::COMPLEX_PRESENCE_KEYS as $key) {
            if (array_key_exists($key, $filters)) {
                return false;
            }
        }
        foreach (self::COMPLEX_VALUE_KEYS as $key) {
            if (array_key_exists($key, $filters) && $filters[$key] !== null && $filters[$key] !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * 取普通分类的 total：命中缓存直接返回，未命中单飞计算一份。
     *
     * @param Query                $base    已含除「分类条件」与 `order` 外的全部条件（可见性、禁用分类、其它筛选）
     * @param array<string, mixed> $filters `VodPublicService::normalizeFilters()` 的输出
     *
     * @return int 与该组筛选等价的影片总数（0 也会被缓存）
     */
    public function total(Query $base, array $filters): int
    {
        if (!$this->dataCache->enabled()) {
            return $this->compute($base, $filters);
        }

        $key    = $this->key($filters);
        $cached = $this->dataCache->get($key);
        $hit    = self::fromCache($cached);
        if ($hit !== null) {
            return $hit;
        }

        // TTL 不超过 600 秒，配置更短就用配置值。
        $ttl     = min(DataCache::VOD_PUBLIC_MAX_TTL_SECONDS, $this->dataCache->ttl());
        $lockKey = 'vod_list_total:lock:' . md5($key);
        $token   = $this->singleFlight->acquire($lockKey, self::LOCK_TTL_SECONDS);

        if ($token === null) {
            // 别人在算：读 Fresh 绕过 L0 请求内备忘，否则抢锁前那次未命中会被备忘住，
            // 赢家写完缓存、锁释放后仍然读 null，单飞白做（同 ）。
            $waited = self::fromCache($this->singleFlight->await(
                $lockKey,
                fn (): mixed => $this->dataCache->getFresh($key),
            ));
            if ($waited !== null) {
                return $waited;
            }
            // 锁已释放但仍无缓存（赢家抛异常）或等待超时：自己算一次，不把请求挂住。
        }

        try {
            $total = $this->compute($base, $filters);
            $this->dataCache->put($key, [self::TOTAL_KEY => $total], $ttl);

            return $total;
        } finally {
            // `false`（Valkey 不可用）没有持有锁，不需要释放。
            if (is_string($token)) {
                $this->singleFlight->release($lockKey, $token);
            }
        }
    }

    /**
     * total 不依赖页码、不依赖排序，所以键里只有筛选与域版本（见类文档）。
     *
     * @param array<string, mixed> $filters
     */
    public function key(array $filters): string
    {
        $normalized = $filters;
        unset($normalized['order'], $normalized['sort']);
        ksort($normalized);

        $versions = $this->cacheKey->versions(['config', 'type']);

        // 非法 UTF-8（`?wd=` 里塞坏字节）不能让 `json_encode()` 返回 false 后撞键——与
        // `PageBuilderMacBridge::cachedVodList()` 同处理。
        return $this->cacheKey->make('vod', '_', sprintf(
            'cfg:v%d:type:v%d:total:%s',
            $versions['config'],
            $versions['type'],
            md5((string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        ));
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function compute(Query $base, array $filters): int
    {
        $typeId = (int) ($filters['type_id'] ?? 0);
        $order  = (string) ($filters['order'] ?? '');
        $sort   = (string) ($filters['sort'] ?? 'desc');
        $column = ContentListOrder::COLUMNS[$order] ?? null;

        if ($typeId > 0 && $column !== null && VodTypeListQuery::supports($typeId, $column)) {
            // `window = offset + limit + count(exclude) = 0`：只发两段 COUNT，不取任何行。
            // 同值 id 次序只影响取行顺序，不影响计数，这里按公开列表口径跟 `$sort`。
            return VodTypeListQuery::page($base, $typeId, $column, $sort, $sort, 0, 0, [], true)['total'];
        }

        $query = clone $base;
        if ($typeId > 0) {
            self::applyTypeCondition($query, $typeId);
        }

        return (int) $query->count();
    }

    /**
     * 原 OR 计数口径：`type_id = ? OR type_id_1 = ?`（与 `VodPublicService::buildList()` 改前一致）。
     */
    public static function applyTypeCondition(Query $query, int $typeId): void
    {
        $query->where(static function (Query $q) use ($typeId): void {
            $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
        });
    }

    /**
     * 缓存值 → total；不是本类的形状（含 `null` 未命中）一律当未命中。
     */
    private static function fromCache(mixed $cached): ?int
    {
        if (!is_array($cached) || !array_key_exists(self::TOTAL_KEY, $cached)) {
            return null;
        }
        $total = $cached[self::TOTAL_KEY];

        return is_int($total) && $total >= 0 ? $total : null;
    }
}
