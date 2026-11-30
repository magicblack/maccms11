<?php

declare(strict_types=1);

namespace app\common\service\content;

use think\facade\Db;

/**
 * 按 `content_tag`/`content_class`（`mid`/`rid` 通用外键）读出某条内容的
 * 标签名/扩展分类名，用于详情响应。写入仍由 `TagService::attachIds()`/
 * `KlassService::attachIds()` 负责（它们本身已按 `mid` 参数化，无需再抽）。
 *
 * 抽取自 `VodService::detail()` 内联的读取逻辑（阶段 3A「文章核心」计划
 * 做法第 0 节）；行为逐字保持不变。
 */
final class ContentTaxonomyReader
{
    /**
     * @return array<int, string>
     */
    public function tagNames(int $mid, int $rid, bool $master = false): array
    {
        $tagIds = Db::name('content_tag')->where('mid', $mid)->where('rid', $rid)->order('sort', 'asc')->master($master)->column('tag_id');
        if ($tagIds === []) {
            return [];
        }

        /** @var array<int, string> $namesById */
        $namesById = Db::name('tag')->whereIn('id', $tagIds)->master($master)->column('name', 'id');

        return array_values(array_filter(array_map(
            static fn (int|string $id): ?string => $namesById[(int) $id] ?? null,
            $tagIds,
        )));
    }

    /**
     * @return array<int, string>
     */
    public function classNames(int $mid, int $rid, bool $master = false): array
    {
        $classIds = Db::name('content_class')->where('mid', $mid)->where('rid', $rid)->order('sort', 'asc')->master($master)->column('class_id');
        if ($classIds === []) {
            return [];
        }

        /** @var array<int, string> $namesById */
        $namesById = Db::name('class')->whereIn('id', $classIds)->master($master)->column('name', 'id');

        return array_values(array_filter(array_map(
            static fn (int|string $id): ?string => $namesById[(int) $id] ?? null,
            $classIds,
        )));
    }
}
