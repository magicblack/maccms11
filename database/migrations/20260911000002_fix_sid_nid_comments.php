<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 修正 sid／nid 注释：`vod_down_source.sid`、`vod_down_url.nid`、
 * `user_record.sid`、`user_record.nid` 的原注释写着「下标 0 起」，实际上
 * sid/nid 与 v10 `vod_sid`/`vod_nid` 同口径，都是 **1 起序号**
 * （`mac_play_list` 用 `$key+1`；`danmaku`/`user_record`/`vod_play_fail`
 * 按此引用，`vod_play_source.sid`/`vod_play_url.nid` 的注释本来就没写错，
 * 只有这 4 处写反了）。只改 COMMENT，不改列定义／数据（阶段 2B「影片核心」
 * 计划；同 `20260910000016_fix_mid_comments.php` 做法：新增迁移改注释，
 * 不改已执行的旧 migration）。
 */
final class FixSidNidComments extends Migrator
{
    public function up(): void
    {
        $this->execute("ALTER TABLE `vod_down_source` MODIFY COLUMN `sid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '下载线路序号（1 起序号，与 v10 一致）'");
        $this->execute("ALTER TABLE `vod_down_url` MODIFY COLUMN `nid` smallint unsigned NOT NULL DEFAULT '0' COMMENT '集序号（1 起序号，与 v10 一致）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `sid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '播放线路序号，与 v10 vod_sid 一致（1 起序号）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `nid` smallint unsigned NOT NULL DEFAULT '0' COMMENT '集/章序号，与 v10 vod_nid 一致（1 起序号）'");
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE `vod_down_source` MODIFY COLUMN `sid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '下载线路序号（下标 0 起）'");
        $this->execute("ALTER TABLE `vod_down_url` MODIFY COLUMN `nid` smallint unsigned NOT NULL DEFAULT '0' COMMENT '集序号（下标 0 起）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `sid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '播放线路序号，与 v10 vod_sid 一致（下标 0 起）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `nid` smallint unsigned NOT NULL DEFAULT '0' COMMENT '集/章序号，与 v10 vod_nid 一致（下标 0 起）'");
    }
}
