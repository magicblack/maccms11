<?php

declare(strict_types=1);

namespace app\common\service\update;

/**
 * 自动安装策略（协议 §13.1，）。
 *
 * 官方签名只代表发布授权，不等于站点安装授权：默认只提示；只有站长显式开启
 * `auto_install_security` 且清单是已验签的 `security` 安全补丁时才自动安装；普通更新
 * 仍必须有管理员显式确认的版本号。签名 `severity/patch_kind` 无法被前端伪造（已在签名覆盖内）。
 */
final class UpdateInstallPolicy
{
    public const DECISION_AUTO   = 'auto';
    public const DECISION_MANUAL = 'manual';

    /**
     * @param string|null $confirmedVersion 管理员二次确认传入的目标版本（未确认传 null）
     *
     * @return self::DECISION_*
     *
     * @throws UpdateVerificationException
     */
    public function decide(VerifiedManifest $manifest, bool $autoInstallSecurity, ?string $confirmedVersion, int $requestedBy): string
    {
        if ($confirmedVersion !== null && $confirmedVersion !== '') {
            if ($confirmedVersion !== $manifest->version || $requestedBy < 1) {
                throw new UpdateVerificationException(UpdateErrorCode::NOT_AUTHORIZED, 'confirm');
            }

            return self::DECISION_MANUAL;
        }

        if ($autoInstallSecurity && $manifest->patchKind === 'security' && $manifest->severity === 'security' && $manifest->isUpdate) {
            return self::DECISION_AUTO;
        }

        throw new UpdateVerificationException(UpdateErrorCode::NOT_AUTHORIZED, 'auto install not authorized');
    }
}
