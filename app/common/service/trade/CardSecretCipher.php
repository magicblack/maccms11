<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\service\security\AppSecretService;
use app\common\util\AuditPayloadCrypto;
use RuntimeException;

/**
 * 充值卡口令的可逆加密：`card.encrypted_password` 与商城订单 `delivery.card_pwd` 都存这里产出的密文，
 * 只在交给卡的持有会员（与后台）时解密。算法与存储格式同 {@see AuditPayloadCrypto}（AES-256-GCM，`MACENC1:` 前缀），
 * 密钥是 {@see AppSecretService} 的 `card`。
 */
final class CardSecretCipher
{
    private const SECRET_NAME = 'card';

    public function __construct(private readonly AppSecretService $appSecret)
    {
    }

    /**
     * 环境不支持 AES-256-GCM 时 `AuditPayloadCrypto::encrypt()` 会原样返回明文，这里拒绝——卡密宁可不存也不存明文。
     */
    public function encrypt(string $password): string
    {
        $stored = AuditPayloadCrypto::encrypt($password, $this->appSecret->get(self::SECRET_NAME));
        if (!AuditPayloadCrypto::isEncrypted($stored)) {
            throw new RuntimeException('卡密加密失败：环境不支持 aes-256-gcm');
        }

        return $stored;
    }

    /**
     * 迁移重跑用：`$existing` 解出来就是 `$password` 时原样沿用，否则重新加密。随机 IV 每次加密结果都不同，
     * 不沿用的话重跑会改写已迁入的行（迁移要求重跑不改行）。
     */
    public function encryptReusing(string $password, ?string $existing): string
    {
        if ($existing !== null && AuditPayloadCrypto::isEncrypted($existing) && $this->decrypt($existing) === $password) {
            return $existing;
        }

        return $this->encrypt($password);
    }

    /**
     * 不是密文（v10 迁来前的旧明文、空串）原样返回；密文解不开（密钥不对、数据损坏）返回空串。
     */
    public function decrypt(string $stored): string
    {
        if (!AuditPayloadCrypto::isEncrypted($stored)) {
            return $stored;
        }

        return AuditPayloadCrypto::decrypt($stored, $this->appSecret->get(self::SECRET_NAME)) ?? '';
    }
}
