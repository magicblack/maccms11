<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：前台影片列表的默认查询 `WHERE status = 1 AND recycled_at IS NULL ORDER BY updated_at DESC, id DESC LIMIT n`
 * （首页、`/api/vods`、分类页不带分类条件时）没有能直接给出顺序的索引，10 万部影片时要对全部可见行 filesort。
 * 加 `(status, recycled_at, updated_at, id)`：排序走索引倒序扫描、取到 n 行即停；同一条件的 `COUNT(*)` 也只扫这个窄索引。
 *
 * 可逆、幂等：按索引名判断是否存在。
 */
final class AddVisibleUpdatedIndexToVod extends Migrator
{
    private const INDEX = 'idx_visible_updated';

    public function up(): void
    {
        $table = $this->table('vod');
        if (!$table->hasIndexByName(self::INDEX)) {
            $table->addIndex(['status', 'recycled_at', 'updated_at', 'id'], ['name' => self::INDEX])->update();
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
