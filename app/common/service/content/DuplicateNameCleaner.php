<?php

declare(strict_types=1);

namespace app\common\service\content;

use think\facade\Db;

/**
 * 「重复数据」一键按重名删除（，v10 `Vod::del`/`Art::del`/`Manga::del` 的 `repeat` + `retain`，
 * `application/admin/controller/Vod.php:792-815`、`Art.php:449-460`、`Manga.php:428-439`）。
 *
 * 重复的判定与 v11 `GET /admin/{vods,arts,mangas}?repeat=1` 列表一致：**未回收**行里 `name` 相同的一组
 * （MySQL 列排序规则下的相等，同 v10 `GROUP BY name`/`v1.vod_name = v2.vod_name`）。`retain=min` 保留每组
 * `id` 最小的一条，`retain=max` 保留最大的一条，其余全部**物理删除**，回收站内的行不动。
 *
 * 删除不自己实现一遍连带清理，而是对每批 id 走各业务 Service 既有的 `recycle()` + `delete()`——
 * 播放源/章节/译文/标签/关联/磁盘图片/缓存/Meili 的清理逻辑因此与手工「回收再清空」逐条相同。
 * 每批 1000 条、每批两个独立事务，不是原子操作；中途失败时已处理的批次不回滚，没处理到的行保持原样
 * （最坏情况是某批已进回收站但未删除，站长可在回收站里看到并处理）。
 */
final class DuplicateNameCleaner
{
    public const RETAIN_MIN = 'min';
    public const RETAIN_MAX = 'max';

    private const CHUNK = 1000;

    /**
     * @param callable(array<int, int>): mixed $recycle 对一批 id 执行 Service 的 `recycle()`
     * @param callable(array<int, int>): int   $delete  对同一批 id 执行 Service 的 `delete()`，返回实际删除数
     *
     * @return int 实际物理删除的行数
     */
    public static function run(string $table, string $retain, callable $recycle, callable $delete): int
    {
        $total = 0;

        while (true) {
            $ids = self::nextDuplicateIds($table, $retain);
            if ($ids === []) {
                break;
            }

            $recycle($ids);
            $removed = $delete($ids);
            if ($removed === 0) {
                // 没有任何进展（并发改动等）：不空转。
                break;
            }
            $total += $removed;
        }

        return $total;
    }

    /**
     * 还需要删除的行：同名未回收组里存在「更大（retain=max）/更小（retain=min）的兄弟行」的行——即留下组内最大/最小的一条。
     *
     * @return array<int, int>
     */
    private static function nextDuplicateIds(string $table, string $retain): array
    {
        $physical = Db::name($table)->getTable();
        $cmp      = $retain === self::RETAIN_MAX ? '>' : '<';

        return array_map('intval', Db::name($table)
            ->whereNull('recycled_at')
            ->whereRaw("EXISTS (SELECT 1 FROM `{$physical}` d WHERE d.recycled_at IS NULL AND d.name = `{$physical}`.name AND d.id {$cmp} `{$physical}`.id)")
            ->order('id', 'asc')
            ->limit(self::CHUNK)
            ->column('id'));
    }
}
