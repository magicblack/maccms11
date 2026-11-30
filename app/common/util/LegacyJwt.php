<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `JwtService` 的 v11 兼容重实现（阶段 19L「v10 旧入口兼容」计划批次
 * 四，设计文档  第 4.1/
 * 4.2 节）。只实现 v10 会员鉴权实际用到的两件事：签发/校验一个携带
 * `sub`（v10 `user_id`）与 `rnd`（v10 `user_random`，对应 v11
 * `user.random`）两个声明的 HS256 JWT，供
 * `app\common\service\user\LegacyUserAuthResolver` 消费。
 *
 * 不引入第三方 JWT 库（vendor 里没有 firebase/php-jwt 之类的依赖，新增
 * 一个仅为两行 encode/decode 用途的依赖不划算）；算法**硬编码只认
 * HS256**——校验时不读取 token 头里的 `alg` 字段来决定用什么算法验签
 * （经典的"算法混淆"攻击面：如果校验逻辑信任 header 里的 `alg`，攻击者
 * 把它改成 `none` 或非对称算法就可能绕过签名校验），签名比较统一用
 * `hash_equals()`（防时序侧信道）。
 */
final class LegacyJwt
{
    private const ALGORITHM = 'HS256';

    /**
     * 载荷照 v10 `JwtService::encode()`（`application/common/util/JwtService.php:104-118`）：字段顺序
     * `iss`/`iat`/`exp`/`sub`/`rnd`，`sub` 是字符串，头与载荷都用 `JSON_UNESCAPED_SLASHES` 编码（不加
     * `JSON_UNESCAPED_UNICODE`，非 ASCII 的 `iss` 与 v10 一样转成 `\uXXXX`），签出的令牌与 v10 逐字节相同。
     *
     * @return string 形如 `header.payload.signature` 的 JWT 字符串
     */
    public static function encode(int $userId, string $random, string $secret, int $ttlSeconds, string $iss = 'maccms'): string
    {
        $now = time();

        $header  = ['typ' => 'JWT', 'alg' => self::ALGORITHM];
        $payload = [
            'iss' => $iss,
            'iat' => $now,
            'exp' => $now + max(1, $ttlSeconds),
            'sub' => (string) $userId,
            'rnd' => $random,
        ];

        $segments     = [self::b64UrlEncode(self::jsonEncode($header)), self::b64UrlEncode(self::jsonEncode($payload))];
        $signingInput = implode('.', $segments);
        $signature    = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[]   = self::b64UrlEncode($signature);

        return implode('.', $segments);
    }

    /**
     * 校验签名、`alg`、有效期，通过时返回 `['sub' => int, 'rnd' => string]`（`sub` 字符串与整数两种形态都接受：
     * v10 与 #602 之后签出的是字符串，此前 v11 签出的是整数）；
     * 任何一步不满足返回 `null`（调用方按"未登录"处理，不做进一步区分——
     * 与 v10 `checkLogin()` 对 JWT 路径失败时统一返回同一个错误码的既有
     * 口径一致）。
     *
     * @return array{sub: int, rnd: string}|null
     */
    public static function decodeAndVerify(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson  = self::b64UrlDecode($encodedHeader);
        $payloadJson = self::b64UrlDecode($encodedPayload);
        $signature   = self::b64UrlDecode($encodedSignature);
        if ($headerJson === null || $payloadJson === null || $signature === null) {
            return null;
        }

        /** @var array<string, mixed>|null $header */
        $header = json_decode($headerJson, true);
        if (!is_array($header) || ($header['alg'] ?? null) !== self::ALGORITHM) {
            return null;
        }

        $signingInput      = $encodedHeader . '.' . $encodedPayload;
        $expectedSignature = hash_hmac('sha256', $signingInput, $secret, true);
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            return null;
        }

        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < time()) {
            return null;
        }

        $sub = (int) ($payload['sub'] ?? 0);
        $rnd = (string) ($payload['rnd'] ?? '');
        if ($sub < 1 || $rnd === '') {
            return null;
        }

        return ['sub' => $sub, 'rnd' => $rnd];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function jsonEncode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    private static function b64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64UrlDecode(string $data): ?string
    {
        $padded  = str_pad($data, strlen($data) + ((4 - strlen($data) % 4) % 4), '=');
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
