<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 播放页 `player_aaaa.url` / `url_next` 的加密下发（，v10 `All::label_vod_play` 对 `app.encrypt` 的处理，
 * `common/controller/All.php:878-885`，escape 即 v10 `mac_escape()`，`common.php:1708`）。
 *
 * 模式（v10 `app.encrypt`，v11 `legacy.encrypt`）：`0` 原样；`1` escape；`2` 先 escape 再整体 base64。
 * escape 逐字符编码（连字母数字也编）：单字节字符 `%` + 两位大写十六进制，多字节字符 `%u` + 四位大写十六进制
 * （UCS-2 大端）。由播放器脚本（v10 `player.js`）按 `player_aaaa.encrypt` 解密。这只是混淆，不是保密手段。
 */
final class PlayUrlEncoder
{
    private function __construct()
    {
    }

    public static function encode(string $url, int $mode): string
    {
        return match ($mode) {
            1       => self::escape($url),
            2       => base64_encode(self::escape($url)),
            default => $url,
        };
    }

    /** v10 `mac_escape()`：按字符遍历，多字节字符走 UCS-2 十六进制。 */
    public static function escape(string $string): string
    {
        $out    = '';
        $length = mb_strlen($string, 'UTF-8');
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($string, $i, 1, 'UTF-8');
            $out .= strlen($char) > 1
                ? '%u' . strtoupper(bin2hex(mb_convert_encoding($char, 'UCS-2', 'UTF-8')))
                : '%' . strtoupper(bin2hex($char));
        }

        return $out;
    }
}
