<?php

declare(strict_types=1);

namespace app\common\service\update;

/**
 * 已通过签名、时效、重放、版本、运行时、兼容与来源门控的清单（协议 §5）。
 *
 * 字段全部来自已验签的规范字节；`manifestSha256` 是清单原始字节摘要（审计/执行器核对用）。
 * `isUpdate=false` 表示清单合法但版本不高于本站（协议 V7，不产生提示、不是错误）。
 */
final class VerifiedManifest
{
    /**
     * @param array{php:string, db:list<string>, web:list<string>}            $runtime
     * @param array{schema_version_max:int, min_client:?string}               $compat
     * @param array{kind:string, url:string, sha256:string, size:int, format:string} $artifact
     */
    public function __construct(
        public readonly string $channel,
        public readonly int $sequence,
        public readonly string $version,
        public readonly string $publishedAt,
        public readonly string $expiresAt,
        public readonly string $severity,
        public readonly string $patchKind,
        public readonly string $minSupportedVersion,
        public readonly array $runtime,
        public readonly array $compat,
        public readonly array $artifact,
        public readonly string $releaseUrl,
        public readonly ?string $notes,
        public readonly string $manifestSha256,
        public readonly bool $isUpdate,
    ) {
    }
}
