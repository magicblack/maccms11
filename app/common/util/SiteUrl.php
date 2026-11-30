<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `site.site_url`/`site_wapurl` 是不带协议的域名（模板写 `//{$maccms.site_url}`，`mac_check_back_link()` 拿它在对方页面源码里找），
 * v11 `site.url` 带协议。
 */
final class SiteUrl
{
    private function __construct()
    {
    }

    /** `https://www.a.test/` → `www.a.test`；`//www.a.test` 同；子目录保留（`https://a.test/cms/` → `a.test/cms`）。 */
    public static function withoutScheme(string $url): string
    {
        $url = (string) preg_replace('#^[a-z][a-z0-9+.-]*:#i', '', trim($url));

        return trim($url, '/');
    }
}
