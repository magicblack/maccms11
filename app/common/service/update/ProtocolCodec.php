<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * 协议 §4、§6 的字节与时间编解码：base64url（RFC 4648 §5，无填充）、
 * 严格 RFC 3339 UTC（`Z` 结尾）、`key_id = hex(SHA-256(SPKI DER))`。
 *
 * 这些规则必须与 `docker/release/update-sign.php` 的实现逐字节一致——签名工具与客户端
 * 各自实现编码，任何一边改动都要同时改另一边并用 `UpdateProtocolVectorTest` 的固定向量复核。
 */
final class ProtocolCodec
{
    private const MAX_RSA_UNDERDOG_BITS = 3072;

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * 严格解码：只接受 base64url 字符集与合法填充位置；拒绝 `+`/`/`、空白与长度非法。
     * 返回 null 表示不是可接受的 base64url（调用方映射协议错误码）。
     */
    public static function base64UrlDecode(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $padded = strtr($encoded, '-_', '+/');
        $mod    = strlen($padded) % 4;
        if ($mod === 1) {
            return null;
        }
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }

    /** 严格 RFC 3339 UTC：`YYYY-MM-DDTHH:MM:SSZ`，不做时区偏移推断。 */
    public static function parseTimestamp(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) !== 1) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
            return null;
        }

        return $parsed;
    }

    public static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * 公钥 PEM → `key_id`（SPKI DER 的 SHA-256 小写 hex）。非法 PEM 返回 null。
     * RSA 位数不足协议下限（3072）同样返回 null——信任根里出现弱密钥按 `update_trust_invalid` 整份拒绝。
     */
    public static function keyIdFromPublicKeyPem(string $pem): ?string
    {
        try {
            $key = openssl_pkey_get_public($pem);
            if ($key === false) {
                return null;
            }
            $details = openssl_pkey_get_details($key);
            if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < self::MAX_RSA_UNDERDOG_BITS) {
                return null;
            }
            $publicPem = $details['key'] ?? null;
            if (!is_string($publicPem)) {
                return null;
            }
            $der = self::pemBodyBytes($publicPem);
            if ($der === null) {
                return null;
            }

            return hash('sha256', $der);
        } catch (Throwable) {
            return null;
        }
    }

    public static function pemBodyBytes(string $pem): ?string
    {
        $stripped = preg_replace('/-----(?:BEGIN|END) PUBLIC KEY-----|\s+/', '', $pem);
        if (!is_string($stripped) || $stripped === '') {
            return null;
        }
        $decoded = base64_decode($stripped, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    private function __construct()
    {
    }
}
