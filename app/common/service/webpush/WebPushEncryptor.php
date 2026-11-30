<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use RuntimeException;

/**
 * Web Push 消息体加密（RFC 8291 "Message Encryption for Web Push"，
 * 阶段 10「通知体系」计划任务包 10D）：把明文 JSON payload 加密成
 * `aes128gcm` 内容编码（RFC 8188），使推送服务在不解密的前提下转发，
 * 只有持有订阅私钥的浏览器才能还原出通知标题/正文。
 *
 * 算法概要（不做多记录分片——单条通知远小于 4096 字节的记录上限，恒一条
 * 记录）：
 * 1. 生成一次性的服务端临时 EC（P-256）密钥对（"as" = application server）；
 * 2. ECDH(as_private, ua_public) 得到共享密钥（"ua" = user agent，即
 *    `push_subscription.p256dh`）；
 * 3. `HKDF-SHA256(salt=auth_secret, ikm=共享密钥, info="WebPush: info\0"||
 *    ua_public||as_public, len=32)` 得到 IKM；
 * 4. 随机 16 字节记录盐 `salt`，`HKDF-SHA256(salt, IKM, "Content-Encoding:
 *    aes128gcm\0", 16)` 得内容加密密钥 CEK，`HKDF-SHA256(salt, IKM,
 *    "Content-Encoding: nonce\0", 12)` 得 nonce；
 * 5. 明文追加填充分隔符 `0x02`（表示"最后一条记录，无额外填充"）后
 *    AES-128-GCM 加密；
 * 6. 输出 `salt(16) || record_size(4, 大端) || idlen(1) || as_public(idlen)
 *    || 密文||GCM tag`（RFC 8188 头部 + 单条记录）。
 *
 * PHP 8.1+ 内置的 `openssl_pkey_derive()`（ECDH）与 `hash_hkdf()`
 * （HKDF-SHA256）覆盖了全部密码学原语，不需要额外的 Composer 依赖。
 */
final class WebPushEncryptor
{
    private const AUTH_INFO   = "WebPush: info\0";
    private const CEK_INFO    = "Content-Encoding: aes128gcm\0";
    private const NONCE_INFO  = "Content-Encoding: nonce\0";
    private const RECORD_SIZE = 4096;

    /** P-256 未压缩公钥点：1 字节 0x04 前缀 + 32 字节 X + 32 字节 Y。 */
    private const EC_POINT_BYTES = 65;

    /**
     * P-256（prime256v1）SubjectPublicKeyInfo 的固定 DER 前缀（26 字节），
     * 后面直接拼上 65 字节原始未压缩公钥点即是完整的 SPKI DER——
     * `openssl_pkey_get_public()` 只认标准 SPKI/PEM，不认"裸"椭圆曲线点，
     * 这是把 `push_subscription.p256dh` 这类裸点包装成可用密钥对象的标准
     * 手法（多个语言的 Web Push 实现共用同一段前缀常量）。
     */
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * @param string $plaintext  通知 JSON payload（浏览器 `pushevent.data.json()` 拿到的内容）
     * @param string $p256dhB64Url `push_subscription.p256dh`（订阅公钥，base64url，未压缩点）
     * @param string $authB64Url   `push_subscription.auth`（订阅认证密钥，base64url，16 字节）
     *
     * @return string 可直接作为 HTTP 请求体的二进制串（`Content-Encoding: aes128gcm`）
     *
     * @throws RuntimeException 订阅公钥格式无效、ECDH/加密失败
     */
    public static function encrypt(string $plaintext, string $p256dhB64Url, string $authB64Url): string
    {
        $uaPublicRaw = self::base64UrlDecode($p256dhB64Url);
        $authSecret  = self::base64UrlDecode($authB64Url);

        if (strlen($uaPublicRaw) !== self::EC_POINT_BYTES || $uaPublicRaw[0] !== "\x04") {
            throw new RuntimeException('订阅公钥（p256dh）格式无效：应为 65 字节未压缩点');
        }

        // 独立审核 P2：本类恒发单条 RFC 8188 记录（不做多记录分片），
        // 明文加上 1 字节填充分隔符不能超过 RECORD_SIZE。目前受
        // push_queue.title/body 列宽限制实际不可能触发，这里加一道显式
        // 防御性断言，避免未来列宽放宽或调用方绕过列宽时静默截断/产出
        // 无法被正确解密的记录。
        if (strlen($plaintext) + 1 > self::RECORD_SIZE) {
            throw new RuntimeException(sprintf('消息体过长（%d 字节）：超出单条 aes128gcm 记录容量（含填充分隔符上限 %d 字节）', strlen($plaintext) + 1, self::RECORD_SIZE));
        }

        // `@`：内容合法但点不在 P-256 曲线上等情形会触发 E_WARNING，本仓库
        // 的错误处理器把 warning 提升成异常——这里要的是下面「返回 false 即
        // 抛可预期的 RuntimeException」，同 `SafeHttpClient` 里 `@inet_pton()`
        // 的既有处理口径。
        $uaPublicKey = @openssl_pkey_get_public(self::spkiPemFromRawPoint($uaPublicRaw));
        if ($uaPublicKey === false) {
            throw new RuntimeException('订阅公钥（p256dh）无法解析');
        }

        $ephemeral = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($ephemeral === false) {
            throw new RuntimeException('无法生成一次性 EC 密钥对');
        }

        $details = openssl_pkey_get_details($ephemeral);
        if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('无法读取一次性密钥对的公钥分量');
        }

        $asPublicRaw = "\x04"
            . str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $sharedSecret = @openssl_pkey_derive($uaPublicKey, $ephemeral, 32);
        if ($sharedSecret === false) {
            throw new RuntimeException('ECDH 共享密钥计算失败');
        }

        $keyInfo = self::AUTH_INFO . $uaPublicRaw . $asPublicRaw;
        $ikm     = hash_hkdf('sha256', $sharedSecret, 32, $keyInfo, $authSecret);

        $salt  = random_bytes(16);
        $cek   = hash_hkdf('sha256', $ikm, 16, self::CEK_INFO, $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, self::NONCE_INFO, $salt);

        // RFC 8188 填充：追加分隔符字节，`0x02` 表示"这是最后一条（也是唯一
        // 一条）记录，无需额外填充"。
        $padded = $plaintext . "\x02";

        $tag        = '';
        $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('内容加密失败');
        }

        $header = $salt . pack('N', self::RECORD_SIZE) . chr(strlen($asPublicRaw)) . $asPublicRaw;

        return $header . $ciphertext . $tag;
    }

    private static function spkiPemFromRawPoint(string $rawPoint): string
    {
        $der = (string) hex2bin(self::P256_SPKI_PREFIX_HEX) . $rawPoint;

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function base64UrlDecode(string $data): string
    {
        $normalized = strtr($data, '-_', '+/');
        $padLength  = strlen($normalized) % 4;
        if ($padLength > 0) {
            $normalized .= str_repeat('=', 4 - $padLength);
        }

        return (string) base64_decode($normalized, true);
    }
}
