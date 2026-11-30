<?php

declare(strict_types=1);

namespace app\common\service\notify;

use app\common\service\legacyapi\LegacyApiSupport;

/**
 * 通知跳转链接白名单，照 v10 `admin/controller/Notify.php::sanitizeNotifyLink()`（`:171-185`）：
 * 空串；站内相对路径（`/` 开头且第二个字符不是 `/`）；`http://`、`https://`（不区分大小写）。其余（`javascript:`、
 * `data:`、协议相对 URL `//host`）一律拒绝。放行的值过 `mac_filter_xss`（{@see LegacyApiSupport::filterXss()}）。
 *
 * 偏离 v10（安全）：另外拒绝 `/\` 开头（浏览器把 `\` 当 `/`，`/\evil.test` 等同 `//evil.test`）与含控制字符的值
 * （浏览器解析 URL 前剥掉制表符和换行，`/\t/evil.test` 会变成 `//evil.test`）。两者只在恶意输入下与 v10 不同。
 */
final class NotifyLink
{
    private function __construct()
    {
    }

    public static function isAllowed(string $link): bool
    {
        $link = trim($link);
        if ($link === '') {
            return true;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $link) === 1) {
            return false;
        }
        if ($link[0] === '/') {
            return !isset($link[1]) || ($link[1] !== '/' && $link[1] !== '\\');
        }

        return preg_match('/^https?:\/\//i', $link) === 1;
    }

    /**
     * @return string|null 过滤后的链接；`null` 表示不在白名单内
     */
    public static function sanitize(string $link): ?string
    {
        if (!self::isAllowed($link)) {
            return null;
        }

        $link = trim($link);

        return $link === '' ? '' : LegacyApiSupport::filterXss($link);
    }
}
