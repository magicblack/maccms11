<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 修正 `user_record.type`/`user_record.points` 的列注释（阶段 6「用户中心」
 * 计划前置修正）。
 *
 * `type` 原注释「1收藏 2播放记录 3评分 4想看 …（沿用 v10 ulog_type）」是错的：
 * 权威口径是 v10 `mac_get_ulog_type_text()`（1=browse 2=collect 3=want_see
 * 4=play 5=down），v10 白名单 `['1','2','3','4','5']`，6/7 是空位（v10 评分不
 * 入此表，走 `vod_score` 聚合）。作者裁定在此基础上新增 6=顶踩、7=评分。
 *
 * `points` 原注释「该次行为消耗/获得的积分」只覆盖了 type=1 的情形；作者裁定
 * `points` 语义随 `type` 重载（否决新增列方案），一并修正。
 *
 * 只改 COMMENT，不改列定义／数据（同 `20260910000016_fix_mid_comments.php`／
 * `20260911000002_fix_sid_nid_comments.php` 做法：新增迁移改注释，不改已执行
 * 的旧 migration）。
 */
final class FixUserRecordTypePointsComments extends Migrator
{
    public function up(): void
    {
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `type` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1浏览/付费解锁 2收藏 3想看 4播放(含章节阅读进度) 5下载 6顶踩 7评分（1-5 沿用 v10 ulog_type，6/7 为 v11 新增）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `points` smallint unsigned NOT NULL DEFAULT '0' COMMENT '含义随 type：1=消耗/获得的积分 6=顶踩标记（当前 unsigned，暂只能 0/1 表示，未支持 -1 表示踩）7=评分分值'");
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `type` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '1收藏 2播放记录 3评分 4想看 …（沿用 v10 ulog_type）'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `points` smallint unsigned NOT NULL DEFAULT '0' COMMENT '该次行为消耗/获得的积分'");
    }
}
