<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：后台「重名视频」（`GET /admin/vods?repeat=1`）的查询是
 * `name IN (SELECT name FROM vod WHERE recycled_at IS NULL GROUP BY name HAVING COUNT(*) > 1)`，再按 `name, id` 排序分页。
 * 既有的 `idx_name` 是 64 字符前缀索引，不能用于分组与排序，10 万部影片时子查询要走临时表、外层要回表排序，单次 1.4 秒、
 * 一个请求两次（计数 + 取页）。加 `(recycled_at, name)` 全长索引（InnoDB 二级索引自带主键 `id`）：分组与 `name, id` 排序都在索引上完成。
 *
 * 可逆、幂等：按索引名判断是否存在。
 */
final class AddRecycleNameIndexToVod extends Migrator
{
    private const INDEX = 'idx_recycle_name';

    public function up(): void
    {
        $table = $this->table('vod');
        if (!$table->hasIndexByName(self::INDEX)) {
            $table->addIndex(['recycled_at', 'name'], ['name' => self::INDEX])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('vod');
        if ($table->hasIndexByName(self::INDEX)) {
            $table->removeIndexByName(self::INDEX)->update();
        }
    }
}
