<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;

/**
 * 信任根中的一条密钥（协议 §6.1）。`keyId` 必须等于公钥 SPKI DER 的 SHA-256，
 * 加载时已复核；这里不再自行格式化。
 */
final class TrustKey
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $role,
        public readonly string $publicKeyPem,
        public readonly DateTimeImmutable $notBefore,
        public readonly DateTimeImmutable $notAfter,
        public readonly ?DateTimeImmutable $revokedAt,
    ) {
    }

    public function isRevokedAt(DateTimeImmutable $now): bool
    {
        return $this->revokedAt !== null && $this->revokedAt <= $now;
    }

    public function isValidAt(DateTimeImmutable $now): bool
    {
        return $this->notBefore <= $now && $now <= $this->notAfter;
    }
}
