<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 9 任务包 9B「评论」：评论顶踩复用 `ContentVoteService` 的去重口径
 * （`user_record` 唯一键 `[user_id,mid,type,rid,sid,nid]`，`type=6` 时
 * `points` 编码 `0=踩 1=顶`）。评论顶踩的目标是"评论本身"，不是任何一个
 * 已有的内容模块（`vod`/`art`/`topic`/`actor`/`role`/`website`/`manga`），
 * 若直接借用现有 mid 取值（如 `mid=1` 复用 vod 的编号），`rid` 恰好相同
 * 时会让"给 vod id=5 顶"与"给 comment id=5 顶"落进同一行 `user_record`，
 * 造成真实的数据污染——因此新增 `mid=13` 专表示"评论顶踩去重占位"，不是
 * 内容模块，仅供 `ContentVoteService`（新增 `comment` 内容类型）内部使用，
 * 不出现在任何对外枚举字段。
 *
 * 只改 COMMENT，不改列类型/宽度（`tinyint unsigned` 已能容纳 13）。
 * 可逆、幂等：ALTER MODIFY COLUMN 重复执行只是把注释再设置一次。
 */
final class AddCommentVoteMid extends Migrator
{
    public function up(): void
    {
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga 13=comment（评论顶踩去重占位，非内容模块）'");
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
    }
}
