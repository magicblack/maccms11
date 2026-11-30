<?php

declare(strict_types=1);

namespace migration\support;

/**
 * MySQL `json` 列读出值与 `json_encode()` 文本的相等判断。
 *
 * MySQL 读出 JSON 时会规范化文本：数组/对象的分隔符写成 `", "`/`": "`，对象的键按长度再按字典序重排。
 * 所以 `["f","g"]` 写进去、读出来是 `["f", "g"]`，拿读出值与 `json_encode()` 的结果做字符串比较永远不相等。
 * 这里把两边都解码后比较：对象（关联数组）递归按键排序，列表保持顺序，标量严格比较（类型也要相同）。
 * 任一边不是合法 JSON 时退回原样字符串比较。
 */
final class JsonColumn
{
    public static function same(mixed $stored, string $json): bool
    {
        if ($stored === null) {
            return false;
        }

        $left = json_decode((string) $stored, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return (string) $stored === $json;
        }
        $right = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        return self::canonical($left) === self::canonical($right);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $mapped = array_map(self::canonical(...), $value);
        if (!array_is_list($mapped)) {
            ksort($mapped);
        }

        return $mapped;
    }
}
