<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

/**
 * 主题设计预览令牌的签发与校验。纯函数，密钥与当前
 * 时间都由调用方传入，便于用固定值写出手算期望。
 *
 * 对应 v10 `application/common/util/ThemePreviewAuth.php`：令牌格式
 * `exp.theme.sig`，`sig` 是 `HMAC-SHA256("exp.theme", secret)` 的前 32 个十六进制
 * 字符；TTL 默认 7200 秒、钳制到 300–86400；校验要求格式合法、`exp` 未过期
 * （`exp < now` 才算过期，等于不算）、主题与期望一致、签名 `hash_equals` 通过。
 * 主题名里 `[A-Za-z0-9_-]` 之外的字符先被剔除（v10 `issueToken:21`/`verifyToken:53`）。
 *
 * 不做 v10 的 `verifyAdminSessionPreview`（读 PHP session 的同源管理员预览），
 * 架构强制：v11 后台无 PHP session。
 */
final class ThemePreviewToken
{
    public const DEFAULT_TTL = 7200;

    public const MIN_TTL = 300;

    public const MAX_TTL = 86400;

    /**
     * @return array{token: string, expires_at: int}|null 主题名清洗后为空时返回 null
     */
    public static function issue(string $theme, string $secret, int $now, ?int $ttl = null): ?array
    {
        $theme = self::cleanTheme($theme);
        if ($theme === '') {
            return null;
        }

        $ttl = max(self::MIN_TTL, min(self::MAX_TTL, $ttl ?? self::DEFAULT_TTL));
        $exp = $now + $ttl;

        return ['token' => self::payload($exp, $theme) . '.' . self::signature($exp, $theme, $secret), 'expires_at' => $exp];
    }

    public static function verify(string $token, ?string $expectedTheme, string $secret, int $now): bool
    {
        $token = trim($token);
        if ($token === '' || $secret === '') {
            return false;
        }

        $parts = explode('.', $token, 3);
        if (count($parts) !== 3) {
            return false;
        }

        [$exp, $rawTheme, $sig] = $parts;
        $theme                  = self::cleanTheme($rawTheme);
        if (!ctype_digit($exp) || (int) $exp < $now || $theme === '' || strlen($sig) !== 32) {
            return false;
        }

        if ($expectedTheme !== null && $expectedTheme !== '') {
            $expected = self::cleanTheme($expectedTheme);
            if ($expected !== '' && $theme !== $expected) {
                return false;
            }
        }

        return hash_equals(self::signature((int) $exp, $theme, $secret), $sig);
    }

    private static function cleanTheme(string $theme): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_-]/', '', $theme);
    }

    private static function payload(int $exp, string $theme): string
    {
        return $exp . '.' . $theme;
    }

    private static function signature(int $exp, string $theme, string $secret): string
    {
        return substr(hash_hmac('sha256', self::payload($exp, $theme), $secret), 0, 32);
    }
}
