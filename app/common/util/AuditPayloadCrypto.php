<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 管理员审计载荷的对称加密：
 * AES-256-GCM，存储格式 `MACENC1:` + base64(iv 12 字节 + tag 16 字节 + 密文)，密钥 = sha256(站长配置的密钥)。
 *
 * 与 v10 的差别只在密钥来源：v10 密钥为空时用 `cache_flag` 与表前缀派生，v11 没有这两项配置，改由
 * `AdminAuditRecorder` 在首次加密时随机生成并写回 `security.admin_audit_crypto_secret`。
 * 环境不支持 aes-256-gcm 时 {@see encrypt()} 原样返回明文（同 v10）。
 */
final class AuditPayloadCrypto
{
    public const PREFIX = 'MACENC1:';

    private const METHOD  = 'aes-256-gcm';
    private const IV_LEN  = 12;
    private const TAG_LEN = 16;

    private function __construct()
    {
    }

    public static function encrypt(string $plaintext, string $secret): string
    {
        if ($plaintext === '' || !in_array(self::METHOD, openssl_get_cipher_methods(), true)) {
            return $plaintext;
        }
        $iv  = random_bytes(self::IV_LEN);
        $tag = '';
        $ct  = openssl_encrypt($plaintext, self::METHOD, self::key($secret), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($ct === false || strlen($tag) !== self::TAG_LEN) {
            return $plaintext;
        }

        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /** 不是密文时原样返回；密文解不开（密钥不对、数据损坏）返回 `null`。 */
    public static function decrypt(string $stored, string $secret): ?string
    {
        if (!self::isEncrypted($stored)) {
            return $stored;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < self::IV_LEN + self::TAG_LEN + 1) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, self::IV_LEN + self::TAG_LEN), self::METHOD, self::key($secret), OPENSSL_RAW_DATA, substr($raw, 0, self::IV_LEN), substr($raw, self::IV_LEN, self::TAG_LEN));

        return $plain === false ? null : $plain;
    }

    public static function isEncrypted(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX);
    }

    private static function key(string $secret): string
    {
        return hash('sha256', $secret, true);
    }
}
