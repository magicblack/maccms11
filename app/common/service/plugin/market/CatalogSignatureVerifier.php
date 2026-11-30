<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use Throwable;

final class CatalogSignatureVerifier
{
    /** @param array<string, mixed> $catalog */
    public function verify(array $catalog, string $publicKeyPem): bool
    {
        try {
            $items = $catalog['items'] ?? null;
            if (!is_array($items) || $items === [] || $publicKeyPem === '') {
                return false;
            }
            $algorithm = strtoupper((string) ($catalog['sig_alg'] ?? 'RS256'));
            if ($algorithm !== 'RS256' || !isset($catalog['signature']) || !is_string($catalog['signature'])) {
                return false;
            }
            $signature = base64_decode($catalog['signature'], true);
            if ($signature === false || $signature === '') {
                return false;
            }
            $payload = json_encode(
                ['items' => $items],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
            $key = openssl_pkey_get_public($publicKeyPem);
            if ($key === false) {
                return false;
            }

            return openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
        } catch (Throwable) {
            return false;
        }
    }
}
