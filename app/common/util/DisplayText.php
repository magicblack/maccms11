<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 前台纯文本展示：库内可能已存 HTML 实体（v10 迁移/采集），Twig 默认 escape 会二次编码。
 */
final class DisplayText
{
    public static function decodePlainStoredEntities(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            return $value;
        }

        // 最多两轮，覆盖「实体字符串再次被实体化」的脏数据。
        $again = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $again === $decoded ? $decoded : $again;
    }

    /**
     * 简介等纯文本：多层 HTML 实体还原、去掉形如标签的片段、合并空白。
     * 对齐 v10 `mac_plain_text`。不吞「<速度与激情>」这类书名号文本。
     * 返回未转义文本，输出交给 Twig 自动转义。
     */
    public static function plain(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $str = $value;
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $str) {
                break;
            }
            $str = $decoded;
        }
        $stripped  = preg_replace('#<!--.*?-->|</?[a-zA-Z][a-zA-Z0-9-]*(?:\s[^<>]*)?/?>#s', ' ', $str);
        $str       = is_string($stripped) ? $stripped : $str;
        $str       = str_replace(["\xC2\xA0", "\xE3\x80\x80"], ' ', $str);
        $collapsed = preg_replace('/\s+/u', ' ', $str);

        return trim(is_string($collapsed) ? $collapsed : $str);
    }
}
