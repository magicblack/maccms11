<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use Throwable;

/**
 * 未签名上传通道的可选包签名（，照 v10 `AddonSecureInstaller::verifyPackageSignature()`，`AddonSecureInstaller.php:315-400`）。
 *
 * v10 签的是包内 `package.manifest.json` 的 `files`（相对路径 => sha256）；v11 包本来就有 `manifest.json` 的 `files`
 * （相对路径 => {hash, size}，上传时逐个核对），签的就是它。载荷算法同 v10：`ksort` 后
 * `json_encode(…, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`，`package.sig` 内容是 base64 的 RS256 签名。
 */
final class LocalPackageSignatureVerifier
{
    /** @param array<string, mixed> $files manifest.json 的 files */
    public function verify(array $files, string $signatureBase64, string $publicKeyPem): bool
    {
        try {
            if ($publicKeyPem === '') {
                return false;
            }
            $signature = base64_decode(trim($signatureBase64), true);
            if ($signature === false || $signature === '') {
                return false;
            }
            ksort($files);
            $payload = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $key     = openssl_pkey_get_public($publicKeyPem);
            if ($key === false) {
                return false;
            }

            return openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
        } catch (Throwable) {
            return false;
        }
    }
}
