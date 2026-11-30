<?php

declare(strict_types=1);

namespace app\common\service\update;

/**
 * 官方更新协议的错误分类码（`docs/contracts/update-protocol.md` §14.1， 冻结）。
 *
 * 客户端只暴露机器可读码；界面文案由 #1733 按 `update.error.<code>` 出九种语言，不得把码直接当文案。
 * 新增码必须同时改协议 §14.1 与 openapi 的 `UpdateErrorCode` 枚举，不能只在这里加常量。
 */
final class UpdateErrorCode
{
    public const UNREACHABLE            = 'update_unreachable';
    public const INVALID_RESPONSE       = 'update_invalid_response';
    public const BLOCKED                = 'update_blocked';
    public const SCHEMA_UNSUPPORTED     = 'update_schema_unsupported';
    public const ENVELOPE_INVALID       = 'update_envelope_invalid';
    public const SIGNATURE_INVALID      = 'update_signature_invalid';
    public const SIGNATURE_UNKNOWN_KEY  = 'update_signature_unknown_key';
    public const SIGNATURE_REVOKED      = 'update_signature_revoked';
    public const SIGNATURE_EXPIRED      = 'update_signature_expired';
    public const MANIFEST_INVALID       = 'update_manifest_invalid';
    public const MANIFEST_TOO_LARGE     = 'update_manifest_too_large';
    public const MANIFEST_EXPIRED       = 'update_manifest_expired';
    public const MANIFEST_NOT_YET_VALID = 'update_manifest_not_yet_valid';
    public const MANIFEST_REPLAYED      = 'update_manifest_replayed';
    public const CHANNEL_MISMATCH       = 'update_channel_mismatch';
    public const CLOCK_SKEW             = 'update_clock_skew';
    public const TRUST_UNAVAILABLE      = 'update_trust_unavailable';
    public const TRUST_INVALID          = 'update_trust_invalid';
    public const TRUST_REPLAYED         = 'update_trust_replayed';
    public const SOURCE_NOT_OFFICIAL    = 'update_source_not_official';
    public const ARTIFACT_HASH_MISMATCH = 'update_artifact_hash_mismatch';
    public const ARTIFACT_SIZE_MISMATCH = 'update_artifact_size_mismatch';
    public const ARTIFACT_TOO_LARGE     = 'update_artifact_too_large';
    public const RUNTIME_INCOMPATIBLE   = 'update_runtime_incompatible';
    public const COMPAT_CONFLICT        = 'update_compat_conflict';
    public const VERSION_NOT_SUPPORTED  = 'update_version_not_supported';
    public const RATE_LIMITED           = 'update_rate_limited';
    public const BUSY                   = 'update_busy';
    public const INVALID_TRANSITION     = 'update_invalid_transition';
    public const NOT_AUTHORIZED         = 'update_not_authorized';
    public const CANCELLED              = 'update_cancelled';
    public const INSTALL_FAILED         = 'update_install_failed';
    public const ROLLBACK_REQUIRED      = 'update_rollback_required';

    private function __construct()
    {
    }
}
