<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 统计采集的 User-Agent / Referer 解析，逐行照 v10 `application/common/util/AnalyticsUa.php`：取值集合与判定顺序
 * 都与 v10 相同（小写），v10 迁移来的统计数据与 v11 新写入的数据按同一组取值聚合。纯函数，无 IO。
 *
 * 与 {@see DeviceCategoryClassifier}（desktop/mobile/tablet/bot）并存：后者是 v11 既有的设备类别列，本类写 v10 的
 * `device_type`/`os`/`browser` 三列。
 */
final class AnalyticsUa
{
    private function __construct()
    {
    }

    /** v10 `device()`：android / ios / h5 / web。 */
    public static function device(string $ua): string
    {
        if (preg_match('/Android/i', $ua) === 1) {
            return 'android';
        }
        if (preg_match('/iPhone|iPad|iPod/i', $ua) === 1) {
            return 'ios';
        }
        if (preg_match('/Mobile/i', $ua) === 1) {
            return 'h5';
        }

        return 'web';
    }

    /** v10 `os()`：windows / android / ios / macos / linux / other。 */
    public static function os(string $ua): string
    {
        if ($ua === '') {
            return 'other';
        }
        if (preg_match('/Windows/i', $ua) === 1) {
            return 'windows';
        }
        if (preg_match('/Android/i', $ua) === 1) {
            return 'android';
        }
        if (preg_match('/iPhone|iPad|iPod/i', $ua) === 1) {
            return 'ios';
        }
        if (preg_match('/Mac OS X/i', $ua) === 1) {
            return 'macos';
        }
        if (preg_match('/Linux/i', $ua) === 1) {
            return 'linux';
        }

        return 'other';
    }

    /** v10 `browser()`：edge / chrome / safari / firefox / ie / other。Edge 的 UA 同时含 `Chrome/`，必须先判 `Edg/`。 */
    public static function browser(string $ua): string
    {
        if ($ua === '') {
            return 'other';
        }
        if (preg_match('#Edg/#i', $ua) === 1) {
            return 'edge';
        }
        if (preg_match('#Chrome/#i', $ua) === 1) {
            return 'chrome';
        }
        if (preg_match('#Safari/#i', $ua) === 1) {
            return 'safari';
        }
        if (preg_match('#Firefox/#i', $ua) === 1) {
            return 'firefox';
        }
        if (preg_match('/MSIE|Trident/i', $ua) === 1) {
            return 'ie';
        }

        return 'other';
    }

    /** v10 `refererHost()`：只认 http(s)，返回小写主机名，截到 255（`referer_host` 列宽）。 */
    public static function refererHost(string $referer): string
    {
        $referer = trim($referer);
        if ($referer === '') {
            return '';
        }
        $scheme = strtolower((string) parse_url($referer, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        $host = parse_url($referer, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        return mb_substr(strtolower($host), 0, 255);
    }
}
