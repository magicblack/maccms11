<?php

declare(strict_types=1);

namespace migration\support;

/**
 * v10 Web 推送 VAPID 密钥 → v11 存法。
 *
 * v10（`application/common/util/PushDispatcher.php:15-20`）：`vapid_private` 是 base64url 编码的 32 字节 P-256 私钥标量 d，
 * `vapid_public` 是 base64url 编码的 65 字节未压缩公钥点（`0x04 || X || Y`）。
 *
 * v11（`WebPushSender::assertVapidConfigured()`）：`webpush.vapid_private_key` 存「PEM 私钥再整体 base64」（配置字符串不允许换行），
 * `webpush.vapid_public_key` 存与 v10 相同的 base64url 未压缩点。
 *
 * 转换：把 d 包成 SEC1 `ECPrivateKey`（不带公钥），交给 OpenSSL 由 d 推出公钥，**与 v10 公钥比对一致**后才导出。
 * 不一致说明 v10 两把钥匙本就不配对（v10 运行时签出的 JWT 也验不过），返回 null，由调用方报 warn。
 * 公钥一致是浏览器既有订阅（绑定在 v10 公钥上）升级后继续可用的前提。
 */
final class V10VapidKey
{
    /** prime256v1 的 OID（1.2.840.10045.3.1.7）DER 编码。 */
    private const P256_OID = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";

    private function __construct()
    {
    }

    /**
     * @return string|null v11 `webpush.vapid_private_key` 的值；私钥或公钥格式不对、或两者不配对时为 null
     */
    public static function toStoredPrivateKey(string $v10Private, string $v10Public): ?string
    {
        $d   = self::base64UrlDecode($v10Private);
        $pub = self::base64UrlDecode($v10Public);
        if ($d === null || $pub === null || strlen($d) !== 32 || strlen($pub) !== 65 || $pub[0] !== "\x04") {
            return null;
        }

        // SEQUENCE { INTEGER 1, OCTET STRING d, [0] { OID prime256v1 } }，总长 49 字节。
        $der = "\x30\x31\x02\x01\x01\x04\x20" . $d . "\xa0\x0a" . self::P256_OID;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";

        $key = @openssl_pkey_get_private($pem);
        if ($key === false) {
            return null;
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            return null;
        }
        $derived = "\x04" . str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        if (!hash_equals($pub, $derived)) {
            return null;
        }

        if (!openssl_pkey_export($key, $exported)) {
            return null;
        }

        return base64_encode((string) $exported);
    }

    /** v10 公钥规范化：去掉 base64 填充；不是 65 字节未压缩点时返回 null。 */
    public static function normalizePublicKey(string $v10Public): ?string
    {
        $pub = self::base64UrlDecode($v10Public);
        if ($pub === null || strlen($pub) !== 65 || $pub[0] !== "\x04") {
            return null;
        }

        return rtrim(strtr(base64_encode($pub), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^[A-Za-z0-9_\-+\/]+={0,2}$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr(rtrim($value, '='), '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
