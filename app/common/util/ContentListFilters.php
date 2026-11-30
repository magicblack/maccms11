<?php

declare(strict_types=1);

namespace app\common\util;

use think\db\Query;

/**
 * 公开内容列表 v10 分页筛选参数的解析与条件（，照 v10 `application/common/model/<M>.php::listCacheData()`
 * 的 `paging=yes` 分支）。五个 `*PublicService` 共用，各模块认哪些参数由各自的 `ALLOWED_QUERY_KEYS` 决定。
 *
 * - `ids`：逗号分隔的内容 id，`all` 不过滤；一个合法 id 都没有时结果为空（v10 `IN ('abc')` 同样匹配不到）。
 * - `tid`：`type_id = tid OR type_id_1 = tid`，与其它分类条件是 AND。
 * - `isend`：有该键即取整，为 0/1 时生效（v10 `isset` + `intval` + `in_array(['0','1'])`，空串同样是 0）。
 * - 「任一包含」（vod/art `name`）：v10 `mac_like_arr()`，`%`/`_` 按字面量，去空项（v10 空项变成 `%%` 匹配全部，是缺陷不照搬）。
 * - 「逗号 IN」（actor `area/blood/starsign`、website `area/lang/name`）：v10 `IN (explode(','))`，去空项。
 *
 * ：{@see common()} 解析 v10 的 `letter`/`level`/`year` 与 vod 的 `area/lang/state/version`（同样逗号 IN）。v10 这些参数
 * 都先过 `!empty()`，整串为 `'0'` 等于没传。`letter` 首字符 `0` 且第 3 个字符 `9` → `0..9`；`level=all` → `1..9`；`year` 长度 4
 * 精确、长度 9 两端取整排序后 `BETWEEN`（对整数列与 v10 展开成 `IN` 等价），其它长度不筛选。
 */
final class ContentListFilters
{
    /** `ids` 最多取前几个（防御：v10 不设上限，这里不让一条请求拼出上千个 IN 值）。 */
    private const MAX_IDS = 200;

    /** 「任一包含」最多取前几项（同  `actor`/`director`）。 */
    private const MAX_LIKE_TERMS = 10;

    /** 「逗号 IN」最多取前几项。 */
    private const MAX_IN_TERMS = 50;

    /**
     * 解析出本模块认的条件，形状见 {@see apply()}。`$scalars` 取 `ids`/`tid`/`isend` 的子集；`$like`/`$in` 是「查询参数 => 列名」。
     *
     * @param array<string, mixed>  $query
     * @param array<int, string>    $scalars
     * @param array<string, string> $like
     * @param array<string, string> $in
     *
     * @return array<string, mixed>
     */
    public static function parse(array $query, array $scalars, array $like = [], array $in = []): array
    {
        $filters = [];
        if (in_array('ids', $scalars, true) && ($ids = self::ids($query)) !== null) {
            $filters['ids'] = $ids;
        }
        if (in_array('tid', $scalars, true) && ($tid = self::tid($query)) !== null) {
            $filters['tid'] = $tid;
        }
        if (in_array('isend', $scalars, true) && ($isend = self::isend($query)) !== null) {
            $filters['isend'] = $isend;
        }
        foreach ($like as $param => $column) {
            $terms = self::likeTerms($query, $param);
            if ($terms !== []) {
                $filters['like:' . $column] = $terms;
            }
        }
        foreach ($in as $param => $column) {
            $terms = self::inTerms($query, $param);
            if ($terms !== []) {
                $filters['in:' . $column] = $terms;
            }
        }

        return $filters;
    }

    /**
     * ：v10 `letter`/`level`/`year` 与额外的逗号 IN 参数（`$in`：查询参数 => 列名），形状同 {@see apply()}（另有 `range:<列>`）。
     *
     * @param array<string, mixed>  $query
     * @param array<string, string> $in
     *
     * @return array<string, mixed>
     */
    public static function common(array $query, bool $withYear = false, array $in = []): array
    {
        $filters = [];

        $letter = self::v10NonEmpty($query, 'letter');
        if ($letter !== null) {
            $filters['in:letter'] = ($letter[0] === '0' && ($letter[2] ?? '') === '9')
                ? array_map('strval', range(0, 9))
                : array_map('mb_strtoupper', self::inTerms(['letter' => $letter], 'letter'));
        }

        $level = self::v10NonEmpty($query, 'level');
        if ($level !== null) {
            $filters['in:level'] = $level === 'all' ? range(1, 9) : array_values(array_unique(array_map('intval', self::inTerms(['level' => $level], 'level'))));
        }

        $year = $withYear ? self::v10NonEmpty($query, 'year') : null;
        if ($year !== null && strlen($year) === 4) {
            $filters['in:year'] = [(int) $year];
        } elseif ($year !== null && strlen($year) === 9) {
            $from                  = (int) substr($year, 0, 4);
            $to                    = (int) substr($year, 5, 4);
            $filters['range:year'] = $from <= $to ? [$from, $to] : [$to, $from];
        }

        foreach ($in as $param => $column) {
            if (self::v10NonEmpty($query, $param) !== null && ($terms = self::inTerms($query, $param)) !== []) {
                $filters['in:' . $column] = $terms;
            }
        }

        return $filters;
    }

    /**
     * `null` = 不过滤（没带、空串或 `all`）；`[]` = 一个合法 id 都没有（结果为空）。
     *
     * @param array<string, mixed> $query
     *
     * @return array<int, int>|null
     */
    public static function ids(array $query): ?array
    {
        $raw = $query['ids'] ?? null;
        if (!is_string($raw) || $raw === '' || $raw === 'all') {
            return null;
        }

        $ids = [];
        foreach (explode(',', $raw) as $one) {
            $one = trim($one);
            if ($one !== '' && ctype_digit($one) && (int) $one > 0) {
                $ids[] = (int) $one;
            }
        }

        return array_slice(array_values(array_unique($ids)), 0, self::MAX_IDS);
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function tid(array $query): ?int
    {
        $raw = $query['tid'] ?? null;
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $tid = (int) $raw;

        return $tid > 0 ? $tid : null;
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function isend(array $query): ?int
    {
        if (!array_key_exists('isend', $query) || !is_scalar($query['isend'])) {
            return null;
        }
        $value = (int) $query['isend'];

        return $value === 0 || $value === 1 ? $value : null;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<int, string>
     */
    public static function likeTerms(array $query, string $key): array
    {
        return self::terms($query, $key, self::MAX_LIKE_TERMS);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<int, string>
     */
    public static function inTerms(array $query, string $key): array
    {
        return self::terms($query, $key, self::MAX_IN_TERMS);
    }

    /**
     * 把本类解析出的条件加到查询上。`$filters` 里的键：`ids`（`array<int,int>`）、`tid`（int）、`isend`（int，列名 `$isendColumn`）、
     * `like:<列>`（`array<int,string>`，任一包含）、`in:<列>`（逗号 IN）、`range:<列>`（`[下限, 上限]`，`BETWEEN`）。
     *
     * @param array<string, mixed> $filters
     */
    public static function apply(Query $query, array $filters, string $isendColumn = 'is_end'): void
    {
        if (array_key_exists('ids', $filters)) {
            /** @var array<int, int> $ids */
            $ids = $filters['ids'];
            $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn('id', $ids);
        }

        if (array_key_exists('tid', $filters)) {
            $tid = (int) $filters['tid'];
            $query->where(static function (Query $q) use ($tid): void {
                $q->where('type_id', $tid)->whereOr('type_id_1', $tid);
            });
        }

        if (array_key_exists('isend', $filters)) {
            $query->where($isendColumn, (int) $filters['isend']);
        }

        foreach ($filters as $key => $terms) {
            if (!is_array($terms) || $terms === []) {
                continue;
            }
            if (str_starts_with($key, 'like:')) {
                $column = substr($key, 5);
                $likes  = array_map(static fn (string $t): string => '%' . addcslashes($t, "%_\\") . '%', $terms);
                $query->whereRaw('(' . implode(' OR ', array_fill(0, count($likes), '`' . $column . '` LIKE ?')) . ')', $likes);
            } elseif (str_starts_with($key, 'in:')) {
                $query->whereIn(substr($key, 3), $terms);
            } elseif (str_starts_with($key, 'range:') && count($terms) === 2) {
                $query->whereBetween(substr($key, 6), array_values($terms));
            }
        }
    }

    /**
     * v10 `!empty($param[$key])`：没带、非标量、`''`、`'0'` 都返回 `null`。
     *
     * @param array<string, mixed> $query
     */
    private static function v10NonEmpty(array $query, string $key): ?string
    {
        $raw = $query[$key] ?? null;
        if (!is_scalar($raw)) {
            return null;
        }
        $raw = (string) $raw;

        return $raw === '' || $raw === '0' ? null : $raw;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<int, string>
     */
    private static function terms(array $query, string $key, int $max): array
    {
        $raw = $query[$key] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $terms = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn (string $t): bool => $t !== '')));

        return array_slice($terms, 0, $max);
    }
}
