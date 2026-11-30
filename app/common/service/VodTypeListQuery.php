<?php

declare(strict_types=1);

namespace app\common\service;

use think\db\Query;

/**
 * ：影片分类列表「本分类或它的一级分类」的取数。
 *
 * 原查询把 `type_id = ? OR type_id_1 = ?` 写在同一条排序语句里，优化器只能停在以 `status`
 * 为前缀的 `idx_hits*` 上，扫几万行再逐行过滤分类（issue 正文的线上 EXPLAIN）。这里按 issue
 * 「要做」第 2～6 条拆成两段、各走自己的复合索引，再在 PHP 里归并：
 *
 * - 子分类段：`type_id = ?`（`idx_type_hits*`）；
 * - 父分类段：`type_id_1 = ? AND type_id <> ?`（`idx_type1_hits*`）；两段互斥，
 *   `type_id` 与 `type_id_1` 都等于该分类的行只出现在子分类段；
 * - 计数两段相加，`COUNT(*)` 先摘掉 `ORDER BY`（ThinkPHP 的 `count()` 会把 `order()` 带进 SQL）；
 * - 调用方的排除 id 不写进带 `ORDER BY … LIMIT` 的语句，按排除个数多取后在 PHP 里丢弃；
 * - 先只取 `id, <排序列>`，归并切页后按主键取整行，扫描阶段不 `SELECT *`。
 *
 * 只覆盖现网打满 CPU 的四种排序（`hits`、`hits_month`、`hits_week`、`updated_at`）；其余
 * `by`（`rnd`、`in`、时长/集数等）调用方保持原写法。
 */
final class VodTypeListQuery
{
    /** 本轮拆分的排序键（v11 列名）；`ORDER BY … DESC` 由索引反向扫描。 */
    public const SORT_COLUMNS = ['hits', 'hits_month', 'hits_week', 'updated_at'];

    public static function supports(int $typeId, string $sortColumn): bool
    {
        return $typeId > 0 && in_array($sortColumn, self::SORT_COLUMNS, true);
    }

    /**
     * @param Query     $base       已含除「分类 OR」外的全部条件（可见性、禁用分类、其它筛选），不得带 `order`
     * @param int       $typeId     分类 id（`tid` / PB `type`）
     * @param string    $sortColumn 排序键（`self::SORT_COLUMNS`）
     * @param string    $order      `asc` / `desc`
     * @param string    $idOrder    同排序键相等时的 id 次序（v10 标签跟 `$order`；PB 固定 `desc`）
     * @param int       $offset     偏移（分页 + 标签 `start`）
     * @param int       $limit      本页条数
     * @param list<int> $excludeIds 调用方排除的 id（v10 `not` / PB `not`）
     * @param bool      $withTotal  是否需要总数（`paging=yes` / PB 分页）
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public static function page(
        Query $base,
        int $typeId,
        string $sortColumn,
        string $order,
        string $idOrder,
        int $offset,
        int $limit,
        array $excludeIds = [],
        bool $withTotal = false,
    ): array {
        $excludeIds = array_values(array_unique(array_filter(
            array_map('intval', $excludeIds),
            static fn (int $id): bool => $id > 0
        )));
        // 每段最多会被丢掉 count(排除 id) 行，多取同样多行即可覆盖最坏情况（本页全来自其中一段）。
        $window = max(0, $offset) + max(0, $limit) + count($excludeIds);

        $segments = [
            (clone $base)->where('type_id', $typeId),
            (clone $base)->where('type_id_1', $typeId)->where('type_id', '<>', $typeId),
        ];

        $total  = 0;
        $picked = [];
        foreach ($segments as $segment) {
            $ordered = $segment->order($sortColumn, $order)->order('id', $idOrder);

            if ($withTotal) {
                // ThinkPHP 的 `count()` 在 `order()` 之后调用时会带上 `ORDER BY`：先摘掉（issue 第 3 条）。
                // 调用方排除的 id 只从计数里减掉（issue 第 4 条只禁止写进带 `LIMIT` 的排序语句），
                // 这样 `total` 与原 `think_count` 一致。
                $countQuery = clone $ordered;
                if ($excludeIds !== []) {
                    $countQuery->whereNotIn('id', $excludeIds);
                }
                $total += (int) $countQuery->removeOption('order')->count();
            }

            if ($window === 0) {
                continue;
            }

            /** @var list<array<string, mixed>> $rows */
            $rows = (clone $ordered)->field(['id', $sortColumn])->limit($window)->select()->toArray();
            foreach ($rows as $row) {
                $picked[(int) $row['id']] = [$row[$sortColumn] ?? null, (int) $row['id']];
            }
        }

        $dir   = strtolower($order)   === 'asc' ? 1 : -1;
        $idDir = strtolower($idOrder) === 'asc' ? 1 : -1;
        $items = array_values($picked);
        usort($items, static function (array $a, array $b) use ($dir, $idDir): int {
            $cmp = $a[0] <=> $b[0];

            return $cmp !== 0 ? $dir * $cmp : $idDir * ($a[1] <=> $b[1]);
        });

        if ($excludeIds !== []) {
            $skip  = array_flip($excludeIds);
            $items = array_values(array_filter($items, static fn (array $item): bool => !isset($skip[$item[1]])));
        }

        /** @var list<int> $pageIds */
        $pageIds = array_column(array_slice($items, max(0, $offset), max(0, $limit)), 1);

        $rows = [];
        if ($pageIds !== []) {
            /** @var list<array<string, mixed>> $found */
            $found = (clone $base)->whereIn('id', $pageIds)->select()->toArray();
            $byId  = [];
            foreach ($found as $row) {
                $byId[(int) $row['id']] = $row;
            }
            foreach ($pageIds as $id) {
                if (isset($byId[$id])) {
                    $rows[] = $byId[$id];
                }
            }
        }

        return ['total' => $total, 'rows' => $rows];
    }
}
