<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 主题呈现（mctheme）里常见的 `template/<包>/…` 相对路径 → v11 内建主题公开路径 `/theme/<包>/…`。
 *
 * v11 把 v10 `template/default/asset/img/*` 等出厂图迁到 `public/theme/default/images/` 或保留在 `asset/` 下；
 * 升级站点配置仍写旧相对路径时，前台 `img_url` 与主题呈现读出口须收成可访问地址。
 */
final class ThemeDisplayAssetPath
{
    /** @var array<string, string> 换了文件名的单个文件：v10 `template/{包}/` 后相对片段 → v11 `public/theme/{包}/` 下路径 */
    private const LEGACY_RENAMES = [
        'asset/img/ios_fav.jpg' => 'images/ios_fav.png',
        'load.gif'              => 'images/load.gif',
    ];

    /** v10 的 `asset/img/` 整体移到了 v11 的 `images/`（`public/theme/default/asset/` 下没有 `img/`；favicon.ico、load.gif、ios_fav.png 等） */
    private const LEGACY_IMG_DIR = 'asset/img/';

    public static function toBuiltinPublicPath(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        // 相对的 `template/…` 与站内绝对的 `/template/…` 都收（同 V10CompatExtension::macUrlImg()）；`//` 协议相对、外链、其它站内路径不动。
        if (preg_match('#\A/?template/([^/]+)/(.+)\z#', $url, $m) !== 1) {
            return $url;
        }

        $tpl  = $m[1];
        $rest = $m[2];

        if (isset(self::LEGACY_RENAMES[$rest])) {
            $rest = self::LEGACY_RENAMES[$rest];
        } elseif (str_starts_with($rest, self::LEGACY_IMG_DIR)) {
            $rest = 'images/' . substr($rest, strlen(self::LEGACY_IMG_DIR));
        }

        return '/theme/' . $tpl . '/' . $rest;
    }
}
