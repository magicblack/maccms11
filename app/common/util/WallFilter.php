<?php

declare(strict_types=1);

namespace app\common\util;

use Twig\Markup;

/**
 * v10 `app.wall_filter`（v11 `search.wall_filter`）搜索词回显防墙，照 `application/common.php:4307-4333` `mac_escape_param()`
 * 与 `:4284-4293` `mac_unicode_encode()`：非数字且非空的值，`1` 写成逐字符 `&#码点;`，`2` 换成空串，其余原样。
 *
 * `1` 的结果只含 `&#数字;`，没有可被解释成标签或属性的字符，包成 `Twig\Markup` 交给模板原样输出——浏览器把实体还原成原字，
 * 页面源码里却没有原字（v10 模板 `{$param.wd}` 不转义，效果相同）。
 */
final class WallFilter
{
    public const MODE_OFF    = 0;
    public const MODE_ENCODE = 1;
    public const MODE_EMPTY  = 2;

    public static function apply(mixed $value, int $mode): mixed
    {
        // v10：`!is_numeric($v) && !empty($v)` 才处理（`'0'`、`''`、数字串原样）。
        if (!is_string($value) || is_numeric($value) || $value === '' || $value === '0') {
            return $value;
        }

        return match ($mode) {
            self::MODE_ENCODE => new Markup(self::unicodeEncode($value), 'UTF-8'),
            self::MODE_EMPTY  => '',
            default           => $value,
        };
    }

    /**
     * v10 `mac_param_url()` 结果整组处理（`label_search()`）。
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function applyAll(array $params, int $mode): array
    {
        foreach ($params as $k => $v) {
            $params[$k] = self::apply($v, $mode);
        }

        return $params;
    }

    /**
     * v10 `mac_unicode_encode()`：先转 UCS-2（只覆盖 BMP，与 v10 相同），每两字节一个码点。
     */
    private static function unicodeEncode(string $value): string
    {
        $ucs2 = (string) iconv('UTF-8', 'UCS-2BE//IGNORE', $value);
        $out  = '';
        foreach (str_split($ucs2, 2) as $pair) {
            $out .= '&#' . hexdec(bin2hex($pair)) . ';';
        }

        return $out;
    }
}
