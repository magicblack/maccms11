<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;
use JsonException;

/**
 * 信任根引导（协议 §6.1–§6.4，）。
 *
 * - 文件位置固定 `resources/update/trust-root.json`，随发行物分发、只读；不可由配置、
 *   `update.check_url`、远端响应或清单里的公钥替换。
 * - 引导只认编译进发行物的根指纹集合（{@see self::PINNED_ROOT_FINGERPRINTS}）。正式密钥未落实前
 *   集合为空，站点得到 `update_trust_unavailable`——**不退回不验签**。
 * - 出厂占位文件 `{"schema":…,"enabled":false,"document":"","signatures":[]}` 按「未配置官方渠道」处理。
 * - 信任根文档的 `issued_at` 必须不低于调用方记录的最高值（重放保护）；持久化由 #1733 负责。
 */
final class TrustRootLoader
{
    /** 编译进发行物的根公钥指纹（key_id，小写 hex）。正式密钥落实前必须保持空数组。 */
    public const PINNED_ROOT_FINGERPRINTS = [];

    public const MAX_DOCUMENT_BYTES = 16384;

    private const ENVELOPE_MAX_BYTES = 65536;
    private const ENVELOPE_SCHEMA    = 'cmsai.update.trust-envelope/1';
    private const DOCUMENT_SCHEMA    = 'cmsai.update.trust-root/1';
    private const KEY_ID_PATTERN     = '/\A[0-9a-f]{64}\z/';

    private readonly string $path;

    /** @var list<string> */
    private readonly array $pinnedRootFingerprints;

    /**
     * @param list<string>|null $pinnedRootFingerprints 仅测试注入；生产必须用常量（默认）
     */
    public function __construct(?string $path = null, ?array $pinnedRootFingerprints = null)
    {
        $this->path                   = $path                   ?? dirname(__DIR__, 4) . '/resources/update/trust-root.json';
        $this->pinnedRootFingerprints = $pinnedRootFingerprints ?? self::PINNED_ROOT_FINGERPRINTS;
    }

    /**
     * @param DateTimeImmutable|null $seenIssuedAt 已见最高信任根 `issued_at`
     *
     * @throws UpdateVerificationException
     */
    public function load(?DateTimeImmutable $now = null, ?DateTimeImmutable $seenIssuedAt = null): TrustRoot
    {
        $now  = $now ?? ProtocolCodec::nowUtc();
        $file = $this->readEnvelopeFile();
        $json = $this->decodeObject($file, UpdateErrorCode::TRUST_INVALID);

        self::assertExactKeys($json, ['schema', 'enabled', 'document', 'signatures'], UpdateErrorCode::TRUST_INVALID);
        if (($json['schema'] ?? null) !== self::ENVELOPE_SCHEMA) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'trust envelope schema');
        }
        if ($this->pinnedRootFingerprints === []) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_UNAVAILABLE, 'no pinned root keys');
        }
        if (array_key_exists('enabled', $json)) {
            if (!is_bool($json['enabled'])) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'enabled');
            }
            if ($json['enabled'] === false) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_UNAVAILABLE, 'disabled');
            }
        }

        $document = is_string($json['document'] ?? null) ? ProtocolCodec::base64UrlDecode($json['document']) : null;
        if ($document === null || $document === '') {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'empty document');
        }
        if (strlen($document) > self::MAX_DOCUMENT_BYTES) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'document too large');
        }

        $doc = $this->decodeObject($document, UpdateErrorCode::TRUST_INVALID);
        self::assertExactKeys($doc, ['schema', 'issued_at', 'keys', 'official_hosts'], UpdateErrorCode::TRUST_INVALID);
        if (($doc['schema'] ?? null) !== self::DOCUMENT_SCHEMA) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'trust document schema');
        }

        $issuedAt = is_string($doc['issued_at'] ?? null) ? ProtocolCodec::parseTimestamp($doc['issued_at']) : null;
        if ($issuedAt === null) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'issued_at');
        }
        if ($seenIssuedAt !== null && $issuedAt < $seenIssuedAt) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_REPLAYED);
        }

        $keys          = $this->parseKeys($doc['keys'] ?? null);
        $officialHosts = $this->parseOfficialHosts($doc['official_hosts'] ?? null);

        $this->verifyDocumentSignatures($json['signatures'] ?? null, $keys, $document, $now);

        return new TrustRoot($issuedAt, $keys, $officialHosts, hash('sha256', $document));
    }

    private function readEnvelopeFile(): string
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_UNAVAILABLE, 'trust root missing');
        }
        $size = filesize($this->path);
        if ($size === false || $size > self::ENVELOPE_MAX_BYTES) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'envelope too large');
        }
        $bytes = file_get_contents($this->path);
        if (!is_string($bytes) || $bytes === '') {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_UNAVAILABLE, 'trust root unreadable');
        }

        return $bytes;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeObject(string $bytes, string $code): array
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
     * @param mixed $raw
     *
     * @return array<string, TrustKey>
     */
    private function parseKeys(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'keys');
        }
        $keys = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'key entry');
            }
            self::assertExactKeys($entry, ['key_id', 'alg', 'role', 'public_key_pem', 'not_before', 'not_after', 'revoked_at'], UpdateErrorCode::TRUST_INVALID);

            $keyId = $entry['key_id']         ?? null;
            $role  = $entry['role']           ?? null;
            $pem   = $entry['public_key_pem'] ?? null;
            if (!is_string($keyId) || preg_match(self::KEY_ID_PATTERN, $keyId) !== 1
                                   || ($entry['alg'] ?? null)                  !== 'RS256'
                                   || ($role !== 'root' && $role !== 'manifest')
                                   || !is_string($pem) || $pem === '') {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'key fields');
            }
            if (ProtocolCodec::keyIdFromPublicKeyPem($pem) !== $keyId) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'key_id mismatch');
            }
            $notBefore = is_string($entry['not_before'] ?? null) ? ProtocolCodec::parseTimestamp($entry['not_before']) : null;
            $notAfter  = is_string($entry['not_after'] ?? null) ? ProtocolCodec::parseTimestamp($entry['not_after']) : null;
            if ($notBefore === null || $notAfter === null || $notBefore >= $notAfter) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'key validity');
            }
            $revokedRaw = $entry['revoked_at'] ?? null;
            $revokedAt  = null;
            if ($revokedRaw !== null) {
                $revokedAt = is_string($revokedRaw) ? ProtocolCodec::parseTimestamp($revokedRaw) : null;
                if ($revokedAt === null) {
                    throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'revoked_at');
                }
            }
            if (isset($keys[$keyId])) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'duplicate key_id');
            }
            $keys[$keyId] = new TrustKey($keyId, $role, $pem, $notBefore, $notAfter, $revokedAt);
        }

        $hasRoot = false;
        foreach ($keys as $key) {
            $hasRoot = $hasRoot || $key->role === 'root';
        }
        if (!$hasRoot) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'no root key');
        }

        return $keys;
    }

    /**
     * @param mixed $raw
     *
     * @return list<string>
     */
    private function parseOfficialHosts(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'official_hosts');
        }
        $hosts = [];
        foreach ($raw as $host) {
            if (!is_string($host) || strlen($host) > 253
                                  || preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/i', $host) !== 1
                                  || str_contains($host, '..')) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'official host');
            }
            $normalized = strtolower($host);
            if (!in_array($normalized, $hosts, true)) {
                $hosts[] = $normalized;
            }
        }

        return $hosts;
    }

    /**
     * @param mixed                $raw
     * @param array<string,TrustKey> $keys
     */
    private function verifyDocumentSignatures(mixed $raw, array $keys, string $document, DateTimeImmutable $now): void
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'signatures');
        }
        $pinnedValid = 0;
        foreach ($raw as $signature) {
            if (!is_array($signature) || array_is_list($signature)) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'signature entry');
            }
            self::assertExactKeys($signature, ['key_id', 'alg', 'signature'], UpdateErrorCode::TRUST_INVALID);
            $keyId = $signature['key_id'] ?? null;
            if (!is_string($keyId) || preg_match(self::KEY_ID_PATTERN, $keyId) !== 1 || ($signature['alg'] ?? null) !== 'RS256') {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'signature fields');
            }
            $key = $keys[$keyId] ?? null;
            if ($key === null || $key->role !== 'root') {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'signature key not in document');
            }
            $bytes = is_string($signature['signature'] ?? null) ? ProtocolCodec::base64UrlDecode($signature['signature']) : null;
            if ($bytes === null || $bytes === '' || openssl_verify($document, $bytes, $key->publicKeyPem, OPENSSL_ALGO_SHA256) !== 1) {
                throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'root signature');
            }
            if (in_array($keyId, $this->pinnedRootFingerprints, true) && !$key->isRevokedAt($now) && $key->isValidAt($now)) {
                $pinnedValid++;
            }
        }
        if ($pinnedValid === 0) {
            throw new UpdateVerificationException(UpdateErrorCode::TRUST_INVALID, 'not signed by pinned root');
        }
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
