<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 修正 mid 模块编号注释：schema 快照把 9 与 11 写反（9=website 11=role），
 * 正确为 v10 mac_get_mid_code() 的 9=role 11=website。只改 COMMENT，不改列定义。
 */
final class FixMidComments extends Migrator
{
    public function up(): void
    {
        $this->execute("ALTER TABLE `type` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `content_tag` MODIFY COLUMN `mid` tinyint unsigned NOT NULL COMMENT '1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `content_class` MODIFY COLUMN `mid` tinyint unsigned NOT NULL COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `user_access_log` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `comment` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
        $this->execute("ALTER TABLE `share_log` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga'");
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE `type` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
        $this->execute("ALTER TABLE `content_tag` MODIFY COLUMN `mid` tinyint unsigned NOT NULL COMMENT '1=vod 2=art 3=topic 8=actor 9=website 12=manga'");
        $this->execute("ALTER TABLE `content_class` MODIFY COLUMN `mid` tinyint unsigned NOT NULL COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
        $this->execute("ALTER TABLE `user_record` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
        $this->execute("ALTER TABLE `user_access_log` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
        $this->execute("ALTER TABLE `comment` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
        $this->execute("ALTER TABLE `share_log` MODIFY COLUMN `mid` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '模块 1=vod 2=art 3=topic 8=actor 9=website 11=role 12=manga'");
    }
}
