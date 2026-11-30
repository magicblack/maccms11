<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use RuntimeException;

/**
 * VAPID（RFC 8292）鉴权令牌构造（阶段 10「通知体系」计划任务包 10D）：
 * 给每次投递生成一个短生命周期的 ES256 JWT，放进 `Authorization: vapid
 * t=<jwt>, k=<公钥>` 请求头，供推送服务确认"这是站长自己的服务器"，不需要
 * 站长在每个推送服务商那边单独注册凭据。
 *
 * `config.webpush.vapid_private_key` 存的是标准 PEM 格式的 EC
 * （prime256v1/P-256）私钥（站长用 `openssl ecparam -genkey -name
 * prime256v1 -noout` 之类的标准工具生成），`openssl_sign()` 可以直接读取，
 * 不需要额外的原始字节 <-> PEM 转换；但 `openssl_sign()` 对 EC 密钥产出的
 * 是 ASN.1 DER 编码的 `(r, s)` 签名，JWS ES256（RFC 7518 3.4 节）要求的是
 * `r`/`s` 各自定长 32 字节大端、首尾相接的"原始"格式，两者不通用，必须
 * 显式转换（`derSignatureToRaw()`）。
 */
final class VapidTokenBuilder
{
    /**
     * JWT 有效期：VAPID 规范建议不超过 24 小时，取一半留足时钟偏差与批次
     * 投递耗时的余量。
     */
    private const TTL_SECONDS = 12 * 3600;

    private const P256_FIELD_BYTES = 32;

    /**
     * @throws RuntimeException 私钥格式无效导致签名失败，或 $endpoint 无法解析出 origin
     */
    public static function build(string $privateKeyPem, string $subject, string $endpoint): string
    {
        $header  = self::base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES));
        $payload = self::base64UrlEncode((string) json_encode([
            'aud' => self::audienceOf($endpoint),
            'exp' => time() + self::TTL_SECONDS,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $payload;

        // `@`：私钥格式无效时 openssl_sign() 会触发一条 E_WARNING，本仓库的
        // 错误处理器把 warning 提升成异常（`think\exception\ErrorException`）
        // ——这里要的是下面这行「返回 false 即抛可预期的 RuntimeException」，
        // 不是让底层 warning 被提升成一个语义不明的框架异常类型。
        $ok = @openssl_sign($signingInput, $derSignature, $privateKeyPem, OPENSSL_ALGO_SHA256);
        if ($ok !== true) {
            throw new RuntimeException('VAPID 私钥格式无效或签名失败');
        }

        return $signingInput . '.' . self::base64UrlEncode(self::derSignatureToRaw($derSignature));
    }

    /**
     * @throws RuntimeException $endpoint 不是合法 URL
     */
    public static function audienceOf(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('推送端点 URL 无法解析出 origin：' . $endpoint);
        }

        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * ASN.1 DER `SEQUENCE { INTEGER r, INTEGER s }`（`openssl_sign()` 对 EC
     * 密钥的原生输出格式）转换为 JWS ES256 要求的 `r||s` 原始格式，各定长
     * 32 字节大端——DER 的 INTEGER 可能因为最高位是 1 而带一个前导 0x00
     * 字节（防止被解读成负数），也可能因为数值较小而短于 32 字节，两种
     * 情况都要在这里规整掉。
     *
     * @throws RuntimeException 不是预期的 DER 结构
     */
    private static function derSignatureToRaw(string $der): string
    {
        $offset = 0;
        self::expectTag($der, $offset, 0x30);
        self::readDerLength($der, $offset); // 整个 SEQUENCE 的长度，本方法不需要用到

        $r = self::readDerInteger($der, $offset);
        $s = self::readDerInteger($der, $offset);

        return self::fixedLengthBigEndian($r, self::P256_FIELD_BYTES) . self::fixedLengthBigEndian($s, self::P256_FIELD_BYTES);
    }

    private static function expectTag(string $der, int &$offset, int $expected): void
    {
        if (!isset($der[$offset]) || ord($der[$offset]) !== $expected) {
            throw new RuntimeException('签名 DER 结构异常：期望 tag 0x' . dechex($expected));
        }
        ++$offset;
    }

    private static function readDerLength(string $der, int &$offset): int
    {
        if (!isset($der[$offset])) {
            throw new RuntimeException('签名 DER 结构异常：长度字节缺失');
        }

        $first = ord($der[$offset++]);
        if (($first & 0x80) === 0) {
            return $first;
        }

        $numBytes = $first & 0x7F;
        $length   = 0;
        for ($i = 0; $i < $numBytes; ++$i) {
            if (!isset($der[$offset])) {
                throw new RuntimeException('签名 DER 结构异常：长度字节不完整');
            }
            $length = ($length << 8) | ord($der[$offset++]);
        }

        return $length;
    }

    private static function readDerInteger(string $der, int &$offset): string
    {
        self::expectTag($der, $offset, 0x02);
        $length = self::readDerLength($der, $offset);
        $value  = substr($der, $offset, $length);
        $offset += $length;

        return ltrim($value, "\x00");
    }

    private static function fixedLengthBigEndian(string $value, int $length): string
    {
        if (strlen($value) > $length) {
            $value = substr($value, -$length);
        }

        return str_pad($value, $length, "\x00", STR_PAD_LEFT);
    }
}
