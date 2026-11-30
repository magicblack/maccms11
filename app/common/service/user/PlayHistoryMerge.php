<?php

declare(strict_types=1);

namespace app\common\service\user;

use think\facade\Log;

/**
 * 个人中心「播放记录」（`/user/plays`）的**按片合并**。
 *
 * `user_record` 的唯一键是 `uk_user_obj [user_id,mid,type,rid,sid,nid]`，看一集写一行；
 * 页面原样平铺时同一部剧会有 N 行一模一样的标题（v10 `plays.html` 行内至少还印了集数）。
 * 本类只处理**读**：把逐集行按 `mid:rid` 归组成「一部剧一组」，组内取最新一集作为展示行。
 *
 * 三条硬约束：
 *
 * 1. **必须在分页之前合并**：先按 `per_page` 切页再合并，同一部剧的十几集会挤掉别的剧；
 * 2. **只看组内最新**：当前集 = `created_at` 最大、同值取 `id` 最大者（与
 *    {@see \app\common\service\UserRecordService::list()} 的 `order created_at desc, id desc`
 *    同一排序），组的排序也按这条「当前集」的时间倒序；
 * 3. **不碰写入路径**：`upsert()`/`saveLegacyVodProgress()` 仍是一集一行——换线路时
 *    `sid` 变化需要新行，合并展示不能反过来改唯一键。
 *
 * `group()`/`paginate()` 是纯函数，不查库，便于单测；DB 只由
 * {@see \app\common\service\UserRecordService::listPlayMerged()} 取行。
 */
final class PlayHistoryMerge
{
    /**
     * 单账号一次合并的取行上限。`user_record` 没有单用户行数上限（见
     * `UserRecordService::WRITE_RATE_LIMIT_WINDOW` 文档「已知残余风险」），
     * 长期使用的账号可能有上万行播放记录；超过本上限时只合并最近的这一批，
     * 更老的剧不出现在列表里（截断时记一条 warning，便于线上发现）。
     */
    public const MAX_ROWS = 3000;

    /**
     * 按 `mid:rid` 归组。组内 `latest` 是展示用的「当前集」那一行。
     *
     * @param array<int, array<string, mixed>> $rows `user_record` 原始行，须已按
     *                                                 `created_at desc, id desc` 取回
     *
     * @return array<string, array{latest: array<string, mixed>, ids: list<int>, nids: array<int, true>}> 键为 `mid:rid`，
     *                                                                                                   保持首次出现（= 最新）的顺序；
     *                                                                                                   `nids` 是看过的不同集数
     */
    public function group(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $mid = (int) ($row['mid'] ?? 0);
            $rid = (int) ($row['rid'] ?? 0);
            if ($mid <= 0 || $rid <= 0) {
                continue;
            }
            $key = $mid . ':' . $rid;
            if (!isset($groups[$key])) {
                // 行序已按时间倒序，首次出现即组内最新一集。
                $groups[$key] = ['latest' => $row, 'ids' => [], 'nids' => []];
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $groups[$key]['ids'][] = $id;
            }
            $nid = (int) ($row['nid'] ?? 0);
            if ($nid > 0) {
                // 「看过 N 集」= 有播放记录的不同章节/集数，不要求看到片尾（与需求方确认的口径）。
                $groups[$key]['nids'][$nid] = true;
            }
        }

        return $groups;
    }

    /**
     * 按组分页。`total` 是**组数**（= 列表行数），不是 `user_record` 行数。
     *
     * @param array<string, array{latest: array<string, mixed>, ids: list<int>, nids: array<int, true>}> $groups
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function paginate(array $groups, int $page, int $perPage): array
    {
        $page    = max(1, $page);
        $perPage = max(1, $perPage);
        $total   = count($groups);
        $offset  = ($page - 1) * $perPage;

        $items = [];
        if ($offset < $total) {
            $slice = array_slice(array_values($groups), $offset, $perPage);
            foreach ($slice as $group) {
                $row = $group['latest'];
                // ：整部剧看过的不同集数，模板据此显示「看过 M / 总 N 集」。
                $row['episode_watched'] = count($group['nids']);
                // 组内全部 id：模板 `data-ulog-ids` 据此一次删完整部剧，只给最新一行的 id 会删一留多、刷新后复活。
                $row['group_ids'] = $group['ids'];
                $items[]          = $row;
            }
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 组内全部 `user_record.id`（模板 `data-ulog-ids`，单条删除要一次删掉整部剧）。
     *
     * @param array{latest: array<string, mixed>, ids: list<int>, nids: array<int, true>} $group
     */
    public static function groupIds(array $group): string
    {
        return implode(',', $group['ids']);
    }

    /**
     * 截断提醒：`listPlayMerged()` 取到 `MAX_ROWS + 1` 行时说明被截断。
     * 只记 warning，不中断请求——老剧消失比整页 500 好。
     */
    public static function warnIfTruncated(int $userId, int $rowCount): void
    {
        if ($rowCount <= self::MAX_ROWS) {
            return;
        }

        Log::record(sprintf(
            '播放记录合并已截断：user_id=%d 取行上限 %d（更老的剧不出现在 /user/plays）',
            $userId,
            self::MAX_ROWS,
        ), 'warning');
    }
}
