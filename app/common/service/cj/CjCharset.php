<?php

declare(strict_types=1);

namespace app\common\service\cj;

/**
 * 目标站字符集转码（v10 `Collection::get_html()`）：`source_charset` 非
 * `UTF-8`（大小写不敏感，空值视为已经是 UTF-8）时转码，`//TRANSLIT//IGNORE`
 * 丢弃无法转换的字节而不是整段失败。
 */
final class CjCharset
{
    public static function toUtf8(string $html, string $sourceCharset): string
    {
        if ($sourceCharset === '' || strcasecmp($sourceCharset, 'UTF-8') === 0) {
            return $html;
        }

        $converted = @iconv($sourceCharset, 'UTF-8//TRANSLIT//IGNORE', $html);

        return $converted === false ? $html : $converted;
    }
}
