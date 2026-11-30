<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `content_unlock` 加集/页/话坐标。
 *
 * v10 的购买记录（`mac_ulog`）在「按集/页/话计价」站点里每集/每页/每话各一条，坐标是
 * `ulog_sid`/`ulog_nid`；v11 的 `content_unlock` 此前只有「内容+维度」粒度。新增：
 * - `sid`：vod 为播放/下载线路序号（1 起），art 为页码（1 起），manga 为来源序号（1 起）；
 * - `nid`：vod 为集序号（1 起），manga 为章节序号（1 起），art 恒 0；
 * 整片/整篇/整部计价的记录恒 `(0,0)`，与既有行语义一致，所以既有行不需要回填。
 * 列宽与 v10/`user_record` 一致（`sid` tinyint unsigned、`nid` smallint unsigned）。
 *
 * 唯一键 `uk_user_content` 由 `(user_id,mid,dimension,target_id)` 换成加上 `(sid,nid)` 的六列，
 * 否则同一会员买第二集会撞键。
 *
 * **幂等**：`up()` 先判列/索引形状，已是目标形状不再改；`down()` 先把同
 * `(user_id,mid,dimension,target_id)` 的多行去重（保留最小 id）再恢复旧唯一键，否则恢复会撞键，
 * 同样先判存在性、可重复执行。`down()` 会丢弃多集购买记录里 id 较大的行——这是可逆的代价，
 * 回滚本迁移意味着回到「整部粒度」，那些行在旧语义下没有对应物。
 */
final class AddEpisodeCoordinatesToContentUnlock extends Migrator
{
    public function up(): void
    {
        $table = $this->table('content_unlock');

        if (!$table->hasColumn('sid')) {
            $this->execute("ALTER TABLE `content_unlock` ADD COLUMN `sid` tinyint unsigned NOT NULL DEFAULT '0' COMMENT '坐标一：vod 线路序号/art 页码/manga 来源序号（1 起），整片整篇整部为 0' AFTER `target_id`");
        }
        if (!$table->hasColumn('nid')) {
            $this->execute("ALTER TABLE `content_unlock` ADD COLUMN `nid` smallint unsigned NOT NULL DEFAULT '0' COMMENT '坐标二：vod 集序号/manga 章节序号（1 起），art 与整片整篇整部为 0' AFTER `sid`");
        }

        if ($this->uniqueIndexColumnCount() !== 6) {
            $this->replaceUniqueIndex('`user_id`, `mid`, `dimension`, `target_id`, `sid`, `nid`');
        }
    }

    public function down(): void
    {
        $table = $this->table('content_unlock');

        if ($table->hasColumn('sid') || $table->hasColumn('nid')) {
            // 旧唯一键只认四列：同一内容同一维度的多集/页/话记录里只留 id 最小的一行。
            $this->execute(
                'DELETE c1 FROM `content_unlock` c1 INNER JOIN `content_unlock` c2 '
                . 'ON c1.`user_id` = c2.`user_id` AND c1.`mid` = c2.`mid` AND c1.`dimension` = c2.`dimension` '
                . 'AND c1.`target_id` = c2.`target_id` AND c1.`id` > c2.`id`',
            );
        }

        // 先换回四列唯一键（此时六列键仍在时，去重后的数据同样满足它），再删列。
        if ($this->uniqueIndexColumnCount() !== 4) {
            $this->replaceUniqueIndex('`user_id`, `mid`, `dimension`, `target_id`');
        }

        if ($table->hasColumn('nid')) {
            $this->execute('ALTER TABLE `content_unlock` DROP COLUMN `nid`');
        }
        if ($table->hasColumn('sid')) {
            $this->execute('ALTER TABLE `content_unlock` DROP COLUMN `sid`');
        }
    }

    /**
     * `uk_user_content` 当前包含几列（索引不存在返回 0）。
     */
    private function uniqueIndexColumnCount(): int
    {
        return count($this->fetchAll("SHOW INDEX FROM `content_unlock` WHERE `Key_name` = 'uk_user_content'"));
    }

    private function replaceUniqueIndex(string $columns): void
    {
        $drop = $this->uniqueIndexColumnCount() > 0 ? 'DROP INDEX `uk_user_content`, ' : '';

        $this->execute("ALTER TABLE `content_unlock` {$drop}ADD UNIQUE KEY `uk_user_content` ({$columns})");
    }
}
