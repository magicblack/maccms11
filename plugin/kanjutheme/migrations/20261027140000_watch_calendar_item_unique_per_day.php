<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 追剧日历定排期：同周同片可隔 ≥4 日再次出现；唯一约束从「每快照每片一次」
 * 改为「每快照每日每片一次」。
 */
final class WatchCalendarItemUniquePerDay extends Migrator
{
    public function up(): void
    {
        $hasOld = $this->fetchAll("SHOW INDEX FROM `plugin_kanjutheme_watch_calendar_item` WHERE Key_name = 'uk_snap_vod'");
        if ($hasOld !== []) {
            $this->execute('ALTER TABLE `plugin_kanjutheme_watch_calendar_item` DROP INDEX `uk_snap_vod`');
        }
        $hasNew = $this->fetchAll("SHOW INDEX FROM `plugin_kanjutheme_watch_calendar_item` WHERE Key_name = 'uk_snap_day_vod'");
        if ($hasNew === []) {
            $this->execute(
                'ALTER TABLE `plugin_kanjutheme_watch_calendar_item` ADD UNIQUE INDEX `uk_snap_day_vod` (`snapshot_id`, `bucket_date`, `vod_id`)'
            );
        }
    }

    public function down(): void
    {
        $hasNew = $this->fetchAll("SHOW INDEX FROM `plugin_kanjutheme_watch_calendar_item` WHERE Key_name = 'uk_snap_day_vod'");
        if ($hasNew !== []) {
            $this->execute('ALTER TABLE `plugin_kanjutheme_watch_calendar_item` DROP INDEX `uk_snap_day_vod`');
        }
        $hasOld = $this->fetchAll("SHOW INDEX FROM `plugin_kanjutheme_watch_calendar_item` WHERE Key_name = 'uk_snap_vod'");
        if ($hasOld === []) {
            // 新口径允许同周同片出现在多日；恢复「每快照每片一次」前先去重（每组留 id 最小的一行），
            // 否则 ADD UNIQUE 撞 Duplicate entry、回滚失败。快照条目可由 kanju:watch-calendar-build 重建。
            $this->execute(
                'DELETE t1 FROM `plugin_kanjutheme_watch_calendar_item` t1'
                . ' JOIN `plugin_kanjutheme_watch_calendar_item` t2'
                . ' ON t1.snapshot_id = t2.snapshot_id AND t1.vod_id = t2.vod_id AND t1.id > t2.id'
            );
            $this->execute(
                'ALTER TABLE `plugin_kanjutheme_watch_calendar_item` ADD UNIQUE INDEX `uk_snap_vod` (`snapshot_id`, `vod_id`)'
            );
        }
    }
}
