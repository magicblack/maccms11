#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * 官方更新签名工具。
 *
 * 用途：发布方与测试/QA 用同一套实现生成清单、签名信封与信任根信封；客户端
 * `app/common/service/update/` 只做验签。**不得**把正式私钥放进仓库、日志或响应。
 *
 * 用法：
 *   php docker/release/update-sign.php keygen --private=/tmp/root.pem --public=/tmp/root.pub [--bits=3072]
 *   php docker/release/update-sign.php fingerprint --public=/tmp/root.pub
 *   php docker/release/update-sign.php manifest --artifact=<file> --out=<file> \
 *     --artifact-url=... --version=... --channel=security --sequence=... \
 *     --published-at=2026-11-04T08:00:00Z --expires-at=2026-11-11T08:00:00Z \
 *     --severity=security --patch-kind=security --min-supported-version=... \
 *     --runtime-php=">=8.3 <8.4" --runtime-db=mysql --runtime-web=frankenphp,fpm \
 *     --schema-version-max=... [--min-client=...] --release-url=... [--notes=...] \
 *     [--artifact-kind=release-bundle] [--format=tar.zst]
 *   php docker/release/update-sign.php sign --key=<private.pem> --in=<manifest.json> --out=<envelope.json> [--key-id=<hex>]
 *   php docker/release/update-sign.php sign-trust --key=<private.pem> --document=<trust-root-doc.json> --out=<trust-root.json> [--key-id=<hex>]
 *
 * 退出码：0 成功；1 运行/参数错误；2 用法错误。
 */

const EXIT_OK = 0;
const EXIT_ERROR = 1;
const EXIT_USAGE = 2;

/**
 * @param list<string> $argv
 */
function usage(array $argv): never
{
    fwrite(STDERR, "用法：php {$argv[0]} <keygen|fingerprint|manifest|sign|sign-trust> [--name=value|-name value]...\n");
    exit(EXIT_USAGE);
}

/**
 * @param list<string> $args
 *
 * @return array<string, string>
 */
function parseOptions(array $args): array
{
    $options = [];
    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if (str_starts_with($arg, '--')) {
            $arg = substr($arg, 2);
        } elseif (str_starts_with($arg, '-')) {
            $arg = substr($arg, 1);
        } else {
            fail("无法识别的参数：{$arg}");
        }
        $position = strpos($arg, '=');
        if ($position !== false) {
            $name = substr($arg, 0, $position);
            $value = substr($arg, $position + 1);
        } else {
            $name = $arg;
            if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '-')) {
                fail("参数 --{$name} 缺少取值");
            }
            $value = $args[++$i];
        }
        if ($name === '') {
            fail('空参数名');
        }
        $options[$name] = $value;
    }

    return $options;
}

function fail(string $message): never
{
    fwrite(STDERR, "update-sign: {$message}\n");
    exit(EXIT_ERROR);
}

/**
 * @param array<string, string> $options
 */
function requiredOption(array $options, string $name): string
{
    if (!isset($options[$name]) || $options[$name] === '') {
        fail("缺少 --{$name}");
    }

    return $options[$name];
}

function readBytes(string $path): string
{
    if (!is_file($path) || !is_readable($path)) {
        fail("文件不可读：{$path}");
    }
    $bytes = file_get_contents($path);
    if (!is_string($bytes)) {
        fail("读取失败：{$path}");
    }

    return $bytes;
}

function writeBytes(string $path, string $bytes): void
{
    if (file_put_contents($path, $bytes) === false) {
        fail("写入失败：{$path}");
    }
}

function base64UrlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function keyIdFromPublicKeyPem(string $pem): string
{
    $key = openssl_pkey_get_public($pem);
    if ($key === false) {
        fail('公钥 PEM 无法解析');
    }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 3072) {
        fail('只支持 RSA >= 3072 位的密钥');
    }
    $publicPem = $details['key'] ?? null;
    if (!is_string($publicPem)) {
        fail('无法导出公钥');
    }
    $stripped = preg_replace('/-----(?:BEGIN|END) PUBLIC KEY-----|\s+/', '', $publicPem);
    if (!is_string($stripped) || $stripped === '') {
        fail('公钥 PEM 为空');
    }
    $der = base64_decode($stripped, true);
    if (!is_string($der) || $der === '') {
        fail('公钥 DER 解码失败');
    }

    return hash('sha256', $der);
}

/**
 * @return array{private: string, public: string, key_id: string}
 */
function loadSigningKey(string $privatePath, ?string $expectedKeyId): array
{
    $privatePem = readBytes($privatePath);
    $privateKey = openssl_pkey_get_private($privatePem);
    if ($privateKey === false) {
        fail('私钥 PEM 无法解析');
    }
    $details = openssl_pkey_get_details($privateKey);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 3072) {
        fail('只支持 RSA >= 3072 位的密钥');
    }
    $publicPem = $details['key'] ?? null;
    if (!is_string($publicPem)) {
        fail('无法从私钥导出公钥');
    }
    $keyId = keyIdFromPublicKeyPem($publicPem);
    if ($expectedKeyId !== null && $expectedKeyId !== $keyId) {
        fail('--key-id 与私钥公钥指纹不一致');
    }

    return ['private' => $privatePem, 'public' => $publicPem, 'key_id' => $keyId];
}

/**
 * @param array<string, string> $options
 */
function commandKeygen(array $options): void
{
    $privatePath = requiredOption($options, 'private');
    $publicPath  = requiredOption($options, 'public');
    $bits        = isset($options['bits']) ? (int) $options['bits'] : 3072;
    if ($bits < 3072 || $bits > 8192) {
        fail('--bits 必须在 3072–8192 之间');
    }
    $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false) {
        fail('密钥生成失败');
    }
    if (!openssl_pkey_export($key, $privatePem)) {
        fail('私钥导出失败');
    }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || !is_string($details['key'] ?? null)) {
        fail('公钥导出失败');
    }
    writeBytes($privatePath, $privatePem . "\n");
    writeBytes($publicPath, $details['key']);
    fwrite(STDOUT, keyIdFromPublicKeyPem($details['key']) . "\n");
}

/**
 * @param array<string, string> $options
 */
function commandFingerprint(array $options): void
{
    fwrite(STDOUT, keyIdFromPublicKeyPem(readBytes(requiredOption($options, 'public'))) . "\n");
}

/**
 * @param array<string, string> $options
 */
function commandManifest(array $options): void
{
    $artifactPath = requiredOption($options, 'artifact');
    $bytes        = readBytes($artifactPath);
    $size         = strlen($bytes);
    if ($size < 1) {
        fail('制品为空');
    }
    $sha256 = hash('sha256', $bytes);
    $db     = array_values(array_filter(array_map('trim', explode(',', requiredOption($options, 'runtime-db'))), static fn (string $v): bool => $v !== ''));
    $web    = array_values(array_filter(array_map('trim', explode(',', requiredOption($options, 'runtime-web'))), static fn (string $v): bool => $v !== ''));
    if ($db === [] || $web === []) {
        fail('--runtime-db / --runtime-web 不能为空');
    }
    $manifest = [
        'schema'                => 'cmsai.update.manifest/1',
        'channel'               => requiredOption($options, 'channel'),
        'sequence'              => (int) requiredOption($options, 'sequence'),
        'version'               => requiredOption($options, 'version'),
        'published_at'          => requiredOption($options, 'published-at'),
        'expires_at'            => requiredOption($options, 'expires-at'),
        'severity'              => requiredOption($options, 'severity'),
        'min_supported_version' => requiredOption($options, 'min-supported-version'),
        'runtime'               => [
            'php' => requiredOption($options, 'runtime-php'),
            'db'  => $db,
            'web' => $web,
        ],
        'compat' => ['schema_version_max' => (int) requiredOption($options, 'schema-version-max')],
        'artifact' => [
            'kind'   => $options['artifact-kind'] ?? 'release-bundle',
            'url'    => requiredOption($options, 'artifact-url'),
            'sha256' => $sha256,
            'size'   => $size,
            'format' => $options['format'] ?? 'tar.zst',
        ],
    ];
    if (isset($options['min-client']) && $options['min-client'] !== '') {
        $manifest['compat']['min_client'] = $options['min-client'];
    }
    if (isset($options['notes'])) {
        $manifest['notes'] = $options['notes'];
    }
    $manifest['release_url'] = requiredOption($options, 'release-url');
    $manifest['patch_kind']  = requiredOption($options, 'patch-kind');

    $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    writeBytes(requiredOption($options, 'out'), $json);
    fwrite(STDOUT, $sha256 . "\n");
}

/**
 * @param array<string, string> $options
 */
function commandSign(array $options): void
{
    $key    = loadSigningKey(requiredOption($options, 'key'), $options['key-id'] ?? null);
    $bytes  = readBytes(requiredOption($options, 'in'));
    $signature = '';
    if (!openssl_sign($bytes, $signature, $key['private'], OPENSSL_ALGO_SHA256)) {
        fail('签名失败');
    }
    $envelope = json_encode([
        'schema'    => 'cmsai.update.envelope/1',
        'key_id'    => $key['key_id'],
        'alg'       => 'RS256',
        'manifest'  => base64UrlEncode($bytes),
        'signature' => base64UrlEncode($signature),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    writeBytes(requiredOption($options, 'out'), $envelope);
    fwrite(STDOUT, $key['key_id'] . "\n");
}

/**
 * @param array<string, string> $options
 */
function commandSignTrust(array $options): void
{
    $key       = loadSigningKey(requiredOption($options, 'key'), $options['key-id'] ?? null);
    $document  = readBytes(requiredOption($options, 'document'));
    $signature = '';
    if (!openssl_sign($document, $signature, $key['private'], OPENSSL_ALGO_SHA256)) {
        fail('签名失败');
    }
    $envelope = json_encode([
        'schema'     => 'cmsai.update.trust-envelope/1',
        'enabled'    => true,
        'document'   => base64UrlEncode($document),
        'signatures' => [
            ['key_id' => $key['key_id'], 'alg' => 'RS256', 'signature' => base64UrlEncode($signature)],
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    writeBytes(requiredOption($options, 'out'), $envelope);
    fwrite(STDOUT, $key['key_id'] . "\n");
}

$args = $_SERVER['argv'] ?? [];
array_shift($args);
$command = array_shift($args);
if (!is_string($command) || $command === '') {
    usage($_SERVER['argv'] ?? ['update-sign']);
}
$options = parseOptions($args);

match ($command) {
    'keygen'     => commandKeygen($options),
    'fingerprint' => commandFingerprint($options),
    'manifest'   => commandManifest($options),
    'sign'       => commandSign($options),
    'sign-trust' => commandSignTrust($options),
    default      => usage($_SERVER['argv'] ?? ['update-sign']),
};
exit(EXIT_OK);
