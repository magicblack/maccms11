<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;

/**
 * 邮件退订链接的防伪令牌（阶段 10「通知体系」计划任务包 10B 硬性要求：
 * 「退订链接必须带不可伪造的签名令牌（HMAC + TTL），不得用明文 uid 拼
 * URL」）。
 *
 * 令牌格式：`base64url(uid.type.expireAt) . '.' . hash_hmac('sha256', uid.type.expireAt, secret)`，
 * 全程无状态——不落库、不需要服务端记录"发过哪些令牌"，校验只需要重算一次
 * HMAC 并用 `hash_equals()` 比对（防时序侧信道），加过期时间戳判 TTL。
 * `type` 是 `NotifyTypeRegistry` 登记的通知类型或特殊值 `all`（退订全部
 * 类型的邮件副本）。
 *
 * 签名密钥存 `config.mail.unsubscribe_secret`（`secret` 字段，`SecretMask`
 * 掩码回显）。首次签发令牌时如果为空，自动生成一个随机值并通过
 * `ConfigService::update()` 写回——不需要站长手工填写一个"只有程序自己用
 * 得到"的内部密钥，同时避免密钥硬编码在代码里（硬编码等于人人都能自己算
 * 出合法令牌）。
 */
final class MailUnsubscribeTokenService
{
    private const TTL_SECONDS = 30 * 86400;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function issue(int $userId, string $type): string
    {
        // 内部字段分隔符用 `|`，不用 `.`——`NotifyTypeRegistry` 的类型本身
        // 含 `.`（如 `comment.reply`），用 `.` 分隔会在解码时把 type 错误
        // 拆成多段。外层 token（base64url 段 + `.` + 签名）与内部 payload
        // 是两个独立的分隔层，互不干扰。
        $expireAt = time() + self::TTL_SECONDS;
        $payload  = $userId . '|' . $type . '|' . $expireAt;
        $sig      = hash_hmac('sha256', $payload, $this->secret());

        return self::base64UrlEncode($payload) . '.' . self::base64UrlEncode($sig);
    }

    /**
     * @return array{user_id: int, type: string}
     *
     * @throws ApiException mail_unsubscribe_token_invalid
     */
    public function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        [$encodedPayload, $encodedSig] = $parts;
        $payload                       = self::base64UrlDecode($encodedPayload);
        $sig                           = self::base64UrlDecode($encodedSig);
        if ($payload === null || $sig === null) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        $expectedSig = hash_hmac('sha256', $payload, $this->secret());
        if (!hash_equals($expectedSig, $sig)) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        $segments = explode('|', $payload, 3);
        if (count($segments) !== 3) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        [$userIdRaw, $type, $expireAtRaw] = $segments;
        if (!ctype_digit($userIdRaw) || !ctype_digit($expireAtRaw)) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        if ((int) $expireAtRaw < time()) {
            throw new ApiException(ErrorCode::MailUnsubscribeTokenInvalid);
        }

        return ['user_id' => (int) $userIdRaw, 'type' => $type];
    }

    /**
     * 独立审核 10B 已接受的已知限制：全新部署、`config.mail.unsubscribe_secret`
     * 尚为空时，若两个请求并发首次触发本方法，存在极小的竞态窗口——两边都
     * 读到空值、各自生成一个随机密钥，后写入的那次 `ConfigService::update()`
     * 生效，先发出的令牌若用了另一个密钥签名会校验失败。发生窗口仅限"全新
     * 部署后的第一次签发"这一瞬间，之后 `config.mail.unsubscribe_secret`
     * 恒为非空、直接走上面的提前返回，不再触发生成逻辑。暂不加锁——概率
     * 与影响都极小（最坏情况是极少数最早签发的退订链接失效，用户重新收到
     * 下一封通知邮件时链接又能正常使用），加锁的复杂度收益不成比例。
     */
    private function secret(): string
    {
        $cfg    = $this->configService->get('mail');
        $secret = (string) $cfg['unsubscribe_secret'];
        if ($secret !== '') {
            return $secret;
        }

        $secret = bin2hex(random_bytes(32));
        $this->configService->update('mail', ['unsubscribe_secret' => $secret]);

        return $secret;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $padded  = strtr($value, '-_', '+/');
        $padLen  = (4 - strlen($padded) % 4) % 4;
        $decoded = base64_decode($padded . str_repeat('=', $padLen), true);

        return $decoded === false ? null : $decoded;
    }
}
