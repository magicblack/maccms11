<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;

/**
 * 已通过引导验签的信任根（协议 §6）。只由 {@see TrustRootLoader} 构造；
 * 清单验签与官方主机判定都从这里取，**不接受**配置、响应或清单里携带的公钥。
 */
final class TrustRoot
{
    /**
     * @param array<string, TrustKey> $keys         key_id => key
     * @param list<string>            $officialHosts 已小写的官方主机名（不含端口）
     */
    public function __construct(
        public readonly DateTimeImmutable $issuedAt,
        public readonly array $keys,
        public readonly array $officialHosts,
        public readonly string $documentSha256,
    ) {
    }

    public function key(string $keyId): ?TrustKey
    {
        return $this->keys[$keyId] ?? null;
    }

    /**
     * 主机名必须精确命中 `official_hosts`，且端口为空或 443（协议 §6.5）。
     */
    public function allowsHost(string $host, ?int $port): bool
    {
        if ($port !== null && $port !== 443) {
            return false;
        }

        return in_array(strtolower($host), $this->officialHosts, true);
    }
}
