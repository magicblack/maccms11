<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 分页列表页 `page.canonical` / `page.alternates` 的 href：第 2 页及以后指向当前页码自身（`?page=N`），第 1 页不带 `page`。
 *
 * Google 分页指引：不要把分页序列的第 1 页当作后续页的 canonical，否则第 N 页列出的内容失去经由列表页收录的路径（v10 不输出 canonical，各页按自身地址收录）。
 * 只带 `page`，不带筛选参数（地区/年代/排序等）：筛选组合是同一列表的变体，仍指向无筛选的同页码地址。
 * `page` 不影响输出的页面（如 `/art`、`/manga`、`/label/rank` 频道页，缓存 key 不含查询参数）不调用本类，canonical 照旧指第 1 页。
 */
final class PagedCanonical
{
    public static function of(string $path, mixed $page): string
    {
        $n = is_numeric($page) ? (int) $page : 1;
        if ($n <= 1) {
            return $path;
        }

        return $path . (str_contains($path, '?') ? '&' : '?') . 'page=' . $n;
    }
}
