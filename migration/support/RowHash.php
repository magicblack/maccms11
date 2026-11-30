<?php

declare(strict_types=1);

namespace migration\support;

/**
 * 行内容指纹（独立审核第三轮 P2-3）：迁移账本按行记录写入时的哈希，重跑时用来
 * 判断目标行是否被站长在迁移之后修改过——命中即整步拒绝，不提供覆盖开关。
 *
 * 纯函数，不接触数据库。对传入的列值先做规范化再算哈希：
 * - 键排序（`ksort`），保证列的先后顺序不影响哈希；
 * - 值本身是合法 JSON 文本（`auth`/`extend`/`union_ids`/`type_rules`/`popedom`/
 *   `activity_*` 这类列）时，解码后递归排序 key 再重新编码，避免同一份数据因为
 *   JSON 序列化时的键顺序/转义方式不同而被误判成"改过"。
 */
final class RowHash
{
    /**
     * @param array<string, mixed> $attributes 迁移步骤实际写入目标表的那组列值（即 upsert 用的关联数组）
     */
    public static function compute(array $attributes): string
    {
        ksort($attributes);
        $normalized = array_map(self::normalizeValue(...), $attributes);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded))) {
                return self::normalizeStructure($decoded);
            }
        }

        return $value;
    }

    private static function normalizeStructure(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $mapped = array_map(self::normalizeStructure(...), $value);

        if (array_is_list($mapped)) {
            return $mapped;
        }

        ksort($mapped);

        return $mapped;
    }
}
