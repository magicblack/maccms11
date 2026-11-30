<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 列表链接查询键 → v11 公开列表 API 键。
 *
 * v10：`by` = 排序字段，`order` = `asc`/`desc`；v11：`order` = 排序字段，`sort` = 升降序。
 */
final class ContentListQuery
{
    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    public static function normalizeV10ListParams(array $query): array
    {
        if (isset($query['order']) && is_scalar($query['order'])) {
            $orderRaw = strtolower(trim((string) $query['order']));
            if ($orderRaw === 'asc' || $orderRaw === 'desc') {
                if (!isset($query['sort'])) {
                    $query['sort'] = $orderRaw;
                }
                unset($query['order']);
            }
        }

        if (isset($query['by']) && is_scalar($query['by'])) {
            $by = trim((string) $query['by']);
            if ($by !== '') {
                $query['order'] = ContentListOrder::order(strtolower($by));
                unset($query['by']);
            }
        }

        return $query;
    }
}
