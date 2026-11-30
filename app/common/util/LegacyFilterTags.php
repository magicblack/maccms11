<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `mac_filter_tags()`（`application/common.php:4355`，）：`api.php/provide/*` 的整段输出在 echo 之前经过它，
 * 把模板标签起始 `{:` 与几种可执行 HTML 片段不区分大小写地换成 `*`；数字值原样。
 *
 * v10 作用在 `json_encode()` 之后的整串上；这里作用在编码前的每个字符串值上（数组递归），结果相同：
 * needle 里没有 `"`、`\`、`/` 这类会被 JSON 转义的字符，JSON 结构字符也拼不出任何 needle。
 */
final class LegacyFilterTags
{
    /** @var list<string> */
    public const NEEDLES = ['{:', '<script', '<iframe', '<frameset', '<object', 'onerror'];

    public static function apply(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::apply(...), $value);
        }
        if (!is_string($value) || is_numeric($value)) {
            return $value;
        }

        return str_ireplace(self::NEEDLES, '*', $value);
    }
}
