<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：影片时长排序使用同步的秒数列，避免公开列表按每行正则换算。
 *
 * 生成列覆盖 Service、采集、批量替换以及其他直接写入路径；排序辅助列把 NULL
 * 置后规则也纳入索引。up/down 均可重复执行。
 */
final class AddDurationSecondsToVod extends Migrator
{
    private const SECONDS_COLUMN = 'duration_seconds';

    private const NULL_COLUMN = 'duration_seconds_is_null';

    private const INDEX = 'idx_duration_sort';

    private const DESC_INDEX = 'idx_duration_sort_desc';

    public function up(): void
    {
        if (!$this->hasTable('vod')) {
            return;
        }

        $table = $this->table('vod');
        $name  = $table->getName();

        if (!$table->hasColumn(self::SECONDS_COLUMN)) {
            $this->execute("ALTER TABLE `{$name}` ADD COLUMN `duration_seconds` BIGINT GENERATED ALWAYS AS (CASE
                WHEN `duration` REGEXP '^[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2}$' THEN
                    CAST(SUBSTRING_INDEX(`duration`, ':', 1) AS UNSIGNED) * 3600
                    + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(`duration`, ':', 2), ':', -1) AS UNSIGNED) * 60
                    + CAST(SUBSTRING_INDEX(`duration`, ':', -1) AS UNSIGNED)
                WHEN `duration` REGEXP '^[0-9]{1,3}:[0-9]{1,2}$' THEN
                    CAST(SUBSTRING_INDEX(`duration`, ':', 1) AS UNSIGNED) * 60
                    + CAST(SUBSTRING_INDEX(`duration`, ':', -1) AS UNSIGNED)
                WHEN `duration` REGEXP '^[0-9]+$' THEN
                    CAST(`duration` AS UNSIGNED) * 60
                ELSE NULL
            END) STORED COMMENT '片长文本换算的秒数，无法换算时为 NULL' AFTER `duration`");
        }

        if (!$table->hasColumn(self::NULL_COLUMN)) {
            $this->execute("ALTER TABLE `{$name}` ADD COLUMN `duration_seconds_is_null` TINYINT GENERATED ALWAYS AS (`duration_seconds` IS NULL) STORED COMMENT '片长秒数是否为空，供排序索引置后' AFTER `duration_seconds`");
        }

        $table = $this->table('vod');
        if (!$table->hasIndexByName(self::INDEX)) {
            $this->execute("ALTER TABLE `{$name}` ADD INDEX `idx_duration_sort` (`status`, `recycled_at`, `duration_seconds_is_null`, `duration_seconds`, `id`)");
        }
        if (!$table->hasIndexByName(self::DESC_INDEX)) {
            $this->execute("ALTER TABLE `{$name}` ADD INDEX `idx_duration_sort_desc` (`status`, `recycled_at`, `duration_seconds_is_null`, `duration_seconds` DESC, `id` DESC)");
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('vod')) {
            return;
        }

        $table = $this->table('vod');
        $name  = $table->getName();
        if ($table->hasIndexByName(self::INDEX)) {
            $this->execute("ALTER TABLE `{$name}` DROP INDEX `idx_duration_sort`");
        }
        if ($table->hasIndexByName(self::DESC_INDEX)) {
            $this->execute("ALTER TABLE `{$name}` DROP INDEX `idx_duration_sort_desc`");
        }

        $table   = $this->table('vod');
        $columns = [];
        if ($table->hasColumn(self::NULL_COLUMN)) {
            $columns[] = '`duration_seconds_is_null`';
        }
        if ($table->hasColumn(self::SECONDS_COLUMN)) {
            $columns[] = '`duration_seconds`';
        }
        if ($columns !== []) {
            $this->execute("ALTER TABLE `{$name}` DROP COLUMN " . implode(', DROP COLUMN ', $columns));
        }
    }
}
