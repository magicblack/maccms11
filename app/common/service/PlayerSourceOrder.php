<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 播放 / 下载线路的显示顺序。
 *
 * v10 `player_sort` 开启（出厂开）时按播放器 `sort` **降序**（越大越靠前）重排线路，`array_multisort`
 * 的次级键是以 `sid` 为首键的线路数组，所以 `sort` 并列时 `sid` 小的在前。v11 字典表 `sort` 是「越小越
 * 靠前」（迁移 CLI 已做 `max - v10.sort` 换算），因此这里按 `[sort 升序, sid 升序]` 排，先后与 v10 一致。
 * 原生详情（`VodPublicService`）与旧入口（`LegacyPlayList`）共用本类，不各抄一份。
 */
final class PlayerSourceOrder
{
    /**
     * @param array<int, int> $sortBySid 线路 sid => 字典 `sort`（v11 升序值）
     *
     * @return array<int, int> 按显示顺序排好的 sid 列表
     */
    public static function orderedSids(array $sortBySid): array
    {
        $sids = array_keys($sortBySid);
        usort($sids, static fn (int $a, int $b): int => [$sortBySid[$a], $a] <=> [$sortBySid[$b], $b]);

        return $sids;
    }
}
