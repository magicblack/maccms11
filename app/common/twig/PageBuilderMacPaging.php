<?php

declare(strict_types=1);

namespace app\common\twig;

/**
 * v10 `mac_page_param()` / `mac_url_page()` 的 PB 子集（无全局函数依赖）。
 */
final class PageBuilderMacPaging
{
    public const PAGE_PLACEHOLDER = 'PAGELINK';

    /** v10 `MAC_PAGE_SP` 出厂默认多为 `-`。 */
    public const DEFAULT_PAGE_SP = '-';

    /**
     * @return array<string, mixed>
     */
    public static function pageParam(
        int $recordTotal,
        int $pageSize,
        int $pageCurrent,
        string $pageUrl,
        int $pageHalf = 5,
    ): array {
        if ($recordTotal <= 0) {
            return ['record_total' => 0];
        }

        if ($pageSize < 1) {
            $pageSize = 1;
        }
        if ($pageHalf < 1) {
            $pageHalf = 5;
        }
        if ($pageCurrent < 1) {
            $pageCurrent = 1;
        }

        $pageTotal = (int) ceil($recordTotal / $pageSize);
        if ($pageCurrent > $pageTotal) {
            $pageCurrent = $pageTotal;
        }

        $pageParam = [
            'record_total' => $recordTotal,
            'page_current' => $pageCurrent,
            'page_total'   => $pageTotal,
            'page_sp'      => self::DEFAULT_PAGE_SP,
        ];

        $pagePrev = $pageCurrent - 1;
        if ($pagePrev <= 0) {
            $pagePrev = 1;
        }
        $pageNext = $pageCurrent + 1;
        if ($pageNext > $pageTotal) {
            $pageNext = $pageTotal;
        }
        $pageParam['page_prev'] = $pagePrev;
        $pageParam['page_next'] = $pageNext;

        $pageNum = [];
        if ($pageTotal <= $pageHalf) {
            for ($i = 1; $i <= $pageTotal; $i++) {
                $pageNum[$i] = $i;
            }
        } else {
            $pageNumLeft  = (int) floor($pageHalf / 2);
            $pageNumRight = $pageTotal - $pageHalf;

            if ($pageCurrent <= $pageNumLeft) {
                for ($i = 1; $i <= $pageHalf; $i++) {
                    $pageNum[$i] = $i;
                }
            } elseif ($pageCurrent > $pageNumRight) {
                for ($i = $pageNumRight; $i <= $pageTotal; $i++) {
                    $pageNum[$i] = $i;
                }
            } else {
                for ($i = $pageCurrent - $pageNumLeft; $i <= $pageCurrent + $pageNumLeft; $i++) {
                    $pageNum[$i] = $i;
                }
            }
        }

        $pageParam['page_num']     = $pageNum;
        $pageParam['page_num_min'] = $pageNum !== [] ? min($pageNum) : 1;
        $pageParam['page_num_max'] = $pageNum !== [] ? max($pageNum) : 1;
        $pageParam['page_url']     = $pageUrl;

        return $pageParam;
    }

    public static function urlPage(string $url, int $num, string $pageSp = self::DEFAULT_PAGE_SP): string
    {
        $replacement = $num > 1 ? $pageSp . $num : '';
        $url         = str_replace($pageSp . self::PAGE_PLACEHOLDER, $replacement, $url);
        $url         = str_replace(self::PAGE_PLACEHOLDER, (string) $num, $url);

        return $url;
    }
}
