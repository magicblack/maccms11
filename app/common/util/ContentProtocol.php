<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 正文图片地址存库形态：把 `<upload.protocol>:` 换成 `mac:`，输出时由 {@see ImageProtocol::apply()} 按当时的协议换回，
 * 站长改 `upload.protocol` 后旧正文图片跟着变。
 */
final class ContentProtocol
{
    /** v10 `common/model/Vod.php:747` 的 img src 正则。 */
    private const IMG_SRC = '/<img[\s\S]*?src\s*=\s*[\"|\'](.*?)[\"|\'][\s\S]*?>/';

    private function __construct()
    {
    }

    /**
     * 影片、文章、漫画、专题、演员、角色（v10 各模型 `saveData()`）：只处理 `<img src>`——每个 src 里的 `<protocol>:` 换成 `mac:`，再把全文里
     * 该 src 原串都换成新串（照 v10 两步 `str_replace`）。
     */
    public static function imgSrcToMac(string $html, string $protocol): string
    {
        if ($html === '' || $protocol === '' || preg_match_all(self::IMG_SRC, $html, $match) === false) {
            return $html;
        }
        foreach ($match[1] as $src) {
            $html = str_replace($src, str_replace($protocol . ':', 'mac:', $src), $html);
        }

        return $html;
    }

    /** 网址（v10 `admin/controller/Website.php:203`）：整段正文里的 `<protocol>:` 都换成 `mac:`，不限于图片。 */
    public static function allToMac(string $html, string $protocol): string
    {
        return $protocol === '' ? $html : str_replace($protocol . ':', 'mac:', $html);
    }
}
