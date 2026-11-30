<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;
use JsonException;

/**
 * 清单信封验签与门控（协议 §4、§5、§6.3、§7，）。
 *
 * 顺序固定：信封严格解析 → 解码 `manifest` 原始字节 → 长度上限 → **验签** → 才解析清单 JSON →
 * 字段白名单 → 通道/时效/重放/版本/运行时/兼容/官方来源。任何一步失败只抛
 * {@see UpdateVerificationException}，不返回半成品、不产生安装任务、不写任何状态。
 */
final class UpdateManifestVerifier
{
    public const MAX_MANIFEST_BYTES   = 65536;
    public const MAX_ARTIFACT_BYTES   = 2 * 1024 * 1024 * 1024;
    public const CLOCK_SKEW_SECONDS   = 300;
    public const MIN_VALIDITY_SECONDS = 3600;
    public const MAX_VALIDITY_SECONDS = 604800;

    private const ENVELOPE_SCHEMA    = 'cmsai.update.envelope/1';
    private const MANIFEST_SCHEMA    = 'cmsai.update.manifest/1';
    private const ENVELOPE_MAX_BYTES = 131072;
    private const KEY_ID_PATTERN     = '/\A[0-9a-f]{64}\z/';
    private const VERSION_PATTERN    = '/\A[0-9][0-9A-Za-z._+-]{0,63}\z/';
    private const COMPARABLE         = '/\A\d+(?:\.\d+)*(?:[-+._][0-9A-Za-z.+_-]*)?\z/';
    private const SHA256_PATTERN     = '/\A[0-9a-f]{64}\z/';
    private const FORMAT_PATTERN     = '/\A[a-z0-9.]{1,16}\z/';

    private const MANIFEST_FIELDS = [
        'schema', 'channel', 'sequence', 'version', 'published_at', 'expires_at', 'severity',
        'patch_kind', 'min_supported_version', 'runtime', 'compat', 'artifact', 'release_url', 'notes',
    ];

    public function __construct(private readonly TrustRoot $trustRoot)
    {
    }

    /**
     * @param string $channel 本次请求使用的通道（`stable`|`security`）
     *
     * @throws UpdateVerificationException
     */
    public function verify(string $envelopeBytes, string $channel, SiteState $site, ?DateTimeImmutable $now = null): VerifiedManifest
    {
        $now = $now ?? ProtocolCodec::nowUtc();
        if ($channel !== 'stable' && $channel !== 'security') {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'channel argument');
        }
        if ($envelopeBytes === '' || strlen($envelopeBytes) > self::ENVELOPE_MAX_BYTES) {
            throw new UpdateVerificationException(UpdateErrorCode::ENVELOPE_INVALID, 'size');
        }

        $envelope = self::decodeObject($envelopeBytes, UpdateErrorCode::ENVELOPE_INVALID);
        if (($envelope['schema'] ?? null) !== self::ENVELOPE_SCHEMA) {
            if (is_string($envelope['schema'] ?? null)) {
                throw new UpdateVerificationException(UpdateErrorCode::SCHEMA_UNSUPPORTED, 'envelope schema');
            }
            throw new UpdateVerificationException(UpdateErrorCode::ENVELOPE_INVALID, 'envelope schema');
        }
        self::assertExactKeys($envelope, ['schema', 'key_id', 'alg', 'manifest', 'signature'], UpdateErrorCode::ENVELOPE_INVALID);

        $keyId = $envelope['key_id'] ?? null;
        if (!is_string($keyId) || preg_match(self::KEY_ID_PATTERN, $keyId) !== 1 || ($envelope['alg'] ?? null) !== 'RS256') {
            throw new UpdateVerificationException(UpdateErrorCode::ENVELOPE_INVALID, 'key_id/alg');
        }
        $manifestBytes = is_string($envelope['manifest'] ?? null) ? ProtocolCodec::base64UrlDecode($envelope['manifest']) : null;
        $signature     = is_string($envelope['signature'] ?? null) ? ProtocolCodec::base64UrlDecode($envelope['signature']) : null;
        if ($manifestBytes === null || $manifestBytes === '' || $signature === null || $signature === '') {
            throw new UpdateVerificationException(UpdateErrorCode::ENVELOPE_INVALID, 'base64url');
        }
        if (strlen($manifestBytes) > self::MAX_MANIFEST_BYTES) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_TOO_LARGE);
        }

        $this->assertSignature($keyId, $manifestBytes, $signature, $now);

        $manifest = self::decodeObject($manifestBytes, UpdateErrorCode::MANIFEST_INVALID);
        self::assertExactKeys($manifest, self::MANIFEST_FIELDS, UpdateErrorCode::MANIFEST_INVALID);

        $parsed = $this->parseManifest($manifest);
        if ($parsed['channel'] !== $channel) {
            throw new UpdateVerificationException(UpdateErrorCode::CHANNEL_MISMATCH);
        }

        $this->assertFreshness($parsed['published_at'], $parsed['expires_at'], $now);
        if ($site->highestSequence !== null && $parsed['sequence'] <= $site->highestSequence) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_REPLAYED);
        }

        $isUpdate = self::isNewerVersion($parsed['version'], $site->currentVersion);
        if ($isUpdate) {
            $this->assertVersionSupported($parsed['min_supported_version'], $site->currentVersion);
            $this->assertRuntimeCompatible($parsed['runtime'], $site);
            $this->assertCompatibility($parsed['compat'], $site);
        }

        return new VerifiedManifest(
            $parsed['channel'],
            $parsed['sequence'],
            $parsed['version'],
            $parsed['published_at'],
            $parsed['expires_at'],
            $parsed['severity'],
            $parsed['patch_kind'],
            $parsed['min_supported_version'],
            $parsed['runtime'],
            $parsed['compat'],
            $this->assertOfficialArtifact($parsed['artifact']),
            $parsed['release_url'],
            $parsed['notes'],
            hash('sha256', $manifestBytes),
            $isUpdate,
        );
    }

    private function assertSignature(string $keyId, string $manifestBytes, string $signature, DateTimeImmutable $now): void
    {
        $key = $this->trustRoot->key($keyId);
        if ($key === null || $key->role !== 'manifest') {
            throw new UpdateVerificationException(UpdateErrorCode::SIGNATURE_UNKNOWN_KEY);
        }
        if ($key->isRevokedAt($now)) {
            throw new UpdateVerificationException(UpdateErrorCode::SIGNATURE_REVOKED);
        }
        if (!$key->isValidAt($now)) {
            throw new UpdateVerificationException(UpdateErrorCode::SIGNATURE_EXPIRED);
        }
        if (openssl_verify($manifestBytes, $signature, $key->publicKeyPem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new UpdateVerificationException(UpdateErrorCode::SIGNATURE_INVALID);
        }
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return array{channel:string, sequence:int, version:string, published_at:string, expires_at:string, severity:string, patch_kind:string, min_supported_version:string, runtime:array{php:string, db:list<string>, web:list<string>}, compat:array{schema_version_max:int, min_client:?string}, artifact:array{kind:string, url:string, sha256:string, size:int, format:string}, release_url:string, notes:?string}
     */
    private function parseManifest(array $manifest): array
    {
        if (($manifest['schema'] ?? null) !== self::MANIFEST_SCHEMA) {
            if (is_string($manifest['schema'] ?? null)) {
                throw new UpdateVerificationException(UpdateErrorCode::SCHEMA_UNSUPPORTED, 'manifest schema');
            }
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'manifest schema');
        }

        $channel      = $manifest['channel']               ?? null;
        $version      = $manifest['version']               ?? null;
        $publishedAt  = $manifest['published_at']          ?? null;
        $expiresAt    = $manifest['expires_at']            ?? null;
        $severity     = $manifest['severity']              ?? null;
        $patchKind    = $manifest['patch_kind']            ?? null;
        $minSupported = $manifest['min_supported_version'] ?? null;
        $sequence     = $manifest['sequence']              ?? null;
        if (!is_string($channel) || ($channel !== 'stable' && $channel !== 'security')
                                 || !is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1
                                 || !is_string($publishedAt) || !is_string($expiresAt)
                                 || !is_string($severity) || ($severity !== 'security' && $severity !== 'normal')
                                 || !is_string($patchKind) || ($patchKind !== 'security' && $patchKind !== 'feature' && $patchKind !== 'fix')
                                 || !is_string($minSupported) || preg_match(self::VERSION_PATTERN, $minSupported) !== 1
                                 || !is_int($sequence) || $sequence < 1) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'scalar fields');
        }

        $releaseUrl = $manifest['release_url'] ?? null;
        if (!is_string($releaseUrl) || strlen($releaseUrl) > 2048 || !self::isDisplayableUrl($releaseUrl)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'release_url');
        }
        $notes = $manifest['notes'] ?? null;
        if ($notes !== null && (!is_string($notes) || mb_strlen($notes) > 4000)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'notes');
        }

        return [
            'channel'               => $channel,
            'sequence'              => $sequence,
            'version'               => $version,
            'published_at'          => $publishedAt,
            'expires_at'            => $expiresAt,
            'severity'              => $severity,
            'patch_kind'            => $patchKind,
            'min_supported_version' => $minSupported,
            'runtime'               => $this->parseRuntime($manifest['runtime'] ?? null),
            'compat'                => $this->parseCompat($manifest['compat'] ?? null),
            'artifact'              => $this->parseArtifact($manifest['artifact'] ?? null),
            'release_url'           => $releaseUrl,
            'notes'                 => is_string($notes) ? $notes : null,
        ];
    }

    /**
     * @return array{php:string, db:list<string>, web:list<string>}
     */
    private function parseRuntime(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'runtime');
        }
        self::assertExactKeys($raw, ['php', 'db', 'web'], UpdateErrorCode::MANIFEST_INVALID);
        $php = $raw['php'] ?? null;
        $db  = self::stringList($raw['db'] ?? null);
        $web = self::stringList($raw['web'] ?? null);
        if (!is_string($php) || trim($php) === '' || $db === null || $web === null) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'runtime fields');
        }

        return ['php' => $php, 'db' => $db, 'web' => $web];
    }

    /**
     * @return array{schema_version_max:int, min_client:?string}
     */
    private function parseCompat(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'compat');
        }
        self::assertExactKeys($raw, ['schema_version_max', 'min_client'], UpdateErrorCode::MANIFEST_INVALID);
        $max       = $raw['schema_version_max'] ?? null;
        $minClient = $raw['min_client']         ?? null;
        if (!is_int($max) || $max < 1) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'schema_version_max');
        }
        if ($minClient !== null && (!is_string($minClient) || preg_match(self::VERSION_PATTERN, $minClient) !== 1)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'min_client');
        }

        return ['schema_version_max' => $max, 'min_client' => is_string($minClient) ? $minClient : null];
    }

    /**
     * @return array{kind:string, url:string, sha256:string, size:int, format:string}
     */
    private function parseArtifact(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'artifact');
        }
        self::assertExactKeys($raw, ['kind', 'url', 'sha256', 'size', 'format'], UpdateErrorCode::MANIFEST_INVALID);
        $kind   = $raw['kind']   ?? null;
        $url    = $raw['url']    ?? null;
        $sha    = $raw['sha256'] ?? null;
        $size   = $raw['size']   ?? null;
        $format = $raw['format'] ?? null;
        if ($kind !== 'release-bundle'
            || !is_string($url) || $url === ''
            || !is_string($sha) || preg_match(self::SHA256_PATTERN, $sha) !== 1
            || !is_int($size) || $size < 1 || $size > self::MAX_ARTIFACT_BYTES
            || !is_string($format) || preg_match(self::FORMAT_PATTERN, $format) !== 1) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'artifact fields');
        }

        return ['kind' => $kind, 'url' => $url, 'sha256' => $sha, 'size' => $size, 'format' => $format];
    }

    /**
     * @param array{kind:string, url:string, sha256:string, size:int, format:string} $artifact
     *
     * @return array{kind:string, url:string, sha256:string, size:int, format:string}
     */
    private function assertOfficialArtifact(array $artifact): array
    {
        if (!self::isOfficialArtifactUrl($artifact['url'], $this->trustRoot)) {
            throw new UpdateVerificationException(UpdateErrorCode::SOURCE_NOT_OFFICIAL);
        }

        return $artifact;
    }

    private static function isOfficialArtifactUrl(string $url, TrustRoot $trustRoot): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (!isset($parts['host']) || $parts['host'] === '') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return $trustRoot->allowsHost($parts['host'], $parts['port'] ?? null);
    }

    private function assertFreshness(string $publishedAt, string $expiresAt, DateTimeImmutable $now): void
    {
        $published = ProtocolCodec::parseTimestamp($publishedAt);
        $expires   = ProtocolCodec::parseTimestamp($expiresAt);
        if ($published === null || $expires === null) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'timestamps');
        }
        $validity = $expires->getTimestamp() - $published->getTimestamp();
        if ($validity < self::MIN_VALIDITY_SECONDS || $validity > self::MAX_VALIDITY_SECONDS) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'validity window');
        }
        if ($now > $expires) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_EXPIRED);
        }
        if ($published->getTimestamp() - $now->getTimestamp() > self::CLOCK_SKEW_SECONDS) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_NOT_YET_VALID);
        }
    }

    private function assertVersionSupported(string $minSupported, string $currentVersion): void
    {
        if (preg_match(self::COMPARABLE, $currentVersion) !== 1 || preg_match(self::COMPARABLE, $minSupported) !== 1) {
            return;
        }
        if (version_compare($currentVersion, $minSupported, '<')) {
            throw new UpdateVerificationException(UpdateErrorCode::VERSION_NOT_SUPPORTED);
        }
    }

    /**
     * @param array{php:string, db:list<string>, web:list<string>} $runtime
     */
    private function assertRuntimeCompatible(array $runtime, SiteState $site): void
    {
        if (!self::phpSatisfies($site->phpVersion, $runtime['php'])
            || !in_array($site->db, $runtime['db'], true)
            || !in_array($site->web, $runtime['web'], true)) {
            throw new UpdateVerificationException(UpdateErrorCode::RUNTIME_INCOMPATIBLE);
        }
    }

    /**
     * @param array{schema_version_max:int, min_client:?string} $compat
     */
    private function assertCompatibility(array $compat, SiteState $site): void
    {
        if ($site->schemaVersion > $compat['schema_version_max']) {
            throw new UpdateVerificationException(UpdateErrorCode::COMPAT_CONFLICT, 'schema_version_max');
        }
        if ($compat['min_client'] !== null
            && preg_match(self::COMPARABLE, $compat['min_client']) === 1
            && preg_match(self::COMPARABLE, $site->currentVersion) === 1
            && version_compare($site->currentVersion, $compat['min_client'], '<')) {
            throw new UpdateVerificationException(UpdateErrorCode::COMPAT_CONFLICT, 'min_client');
        }
    }

    private static function phpSatisfies(string $phpVersion, string $constraint): bool
    {
        $tokens = preg_split('/\s+/', trim($constraint));
        if (!is_array($tokens) || $tokens === [] || $tokens === ['']) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'php constraint');
        }
        foreach ($tokens as $token) {
            if (preg_match('/\A(>=|<=|>|<|==|=)(\d+(?:\.\d+){0,3})\z/', $token, $matches) !== 1) {
                throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'php constraint');
            }
            $operator = $matches[1] === '=' ? '==' : $matches[1];
            if (!version_compare($phpVersion, $matches[2], $operator)) {
                return false;
            }
        }

        return true;
    }

    private static function isNewerVersion(string $manifestVersion, string $currentVersion): bool
    {
        if (preg_match(self::COMPARABLE, $manifestVersion) !== 1 || preg_match(self::COMPARABLE, $currentVersion) !== 1) {
            return true;
        }

        return version_compare($manifestVersion, $currentVersion, '>');
    }

    private static function isDisplayableUrl(string $url): bool
    {
        $parts = parse_url($url);

        return $parts !== false
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && isset($parts['host']) && $parts['host'] !== '';
    }

    /**
     * @return list<string>|null
     */
    private static function stringList(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            return null;
        }
        $result = [];
        foreach ($raw as $value) {
            if (!is_string($value) || $value === '' || strlen($value) > 64) {
                return null;
            }
            if (!in_array($value, $result, true)) {
                $result[] = $value;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeObject(string $bytes, string $code): array
    {
        try {
            $decoded = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UpdateVerificationException($code, 'json');
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new UpdateVerificationException($code, 'not an object');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $object
     * @param list<string>         $allowed
     */
    private static function assertExactKeys(array $object, array $allowed, string $code): void
    {
        foreach (array_keys($object) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new UpdateVerificationException($code, 'unknown field');
            }
        }
    }
}
