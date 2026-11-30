<?php

declare(strict_types=1);

namespace app\common\util;

use think\db\BaseQuery;

/**
 * 分页列表「先取当前页 id、再按 id 取行」。
 *
 * `SELECT <宽列> … ORDER BY <没有可用索引的列> LIMIT n` 时，MySQL 要把命中的**全部行**连同 select 列表一起
 * 送进 filesort，大字段（`vod.content`）或按行计算的表达式（文章列表的 `page_count` 对 `content` 做 REPLACE）
 * 都在排序之前算完。10 万部影片的后台默认列表因此要 8 秒以上。排序只带 `id` 时，filesort 的每行很窄，
 * 同样的数据量只要零点几秒；之后再按这一页的 id 取需要的列，宽列与表达式只算这一页。
 */
final class DeferredPage
{
    /**
     * @param BaseQuery                                                  $query 已带好筛选与排序（不带 field/page）
     * @param callable(list<int>): array<int, array<string, mixed>>     $fetch 按 id 取行，返回的每行必须带 `id`
     *
     * @return list<array<string, mixed>> 按 `$query` 的排序排列
     */
    public static function rows(BaseQuery $query, int $page, int $perPage, callable $fetch): array
    {
        $ids = array_values(array_map('intval', (clone $query)->page($page, $perPage)->column('id')));
        if ($ids === []) {
            return [];
        }

        $byId = [];
        foreach ($fetch($ids) as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $rows = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $rows[] = $byId[$id];
            }
        }

        return $rows;
    }
}
