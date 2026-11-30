<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;

/**
 * 安装前复核（协议 §11.2、§13，）。
 *
 * 排队期间上游可能变化：信任根轮换/撤销、清单过期、制品摘要被改、站点授权被关闭、版本或运行时不再兼容。
 * 执行器在切换前必须用这里重新验证；任何一项不满足都不得进入切换，也不会写代码或跑迁移。
 */
final class UpdateTaskVerifier
{
    private readonly TrustRootLoader $trustRootLoader;

    public function __construct(
        private readonly UpdateStateService $state,
        ?TrustRootLoader $trustRootLoader = null,
        private readonly UpdateInstallPolicy $policy = new UpdateInstallPolicy(),
    ) {
        $path                  = getenv('UPDATE_TRUST_ROOT_PATH');
        $pinned                = getenv('UPDATE_PINNED_ROOTS');
        $this->trustRootLoader = $trustRootLoader ?? new TrustRootLoader(
            is_string($path)   && $path   !== '' ? $path : null,
            is_string($pinned) && $pinned !== '' ? array_values(array_filter(array_map('trim', explode(',', $pinned)))) : null,
        );
    }

    public function trustRootFor(string $channel, ?DateTimeImmutable $now = null): TrustRoot
    {
        return $this->trustRootLoader->load($now ?? ProtocolCodec::nowUtc(), $this->state->trustIssuedAt($channel));
    }

    /**
     * @param array<string, mixed> $task
     *
     * @throws UpdateVerificationException
     */
    public function verifyInstall(
        array $task,
        SiteState $site,
        bool $autoInstallSecurity,
        ?string $confirmedVersion = null,
        ?DateTimeImmutable $now = null,
    ): VerifiedManifest {
        $now = $now ?? ProtocolCodec::nowUtc();
        if (($task['action'] ?? null) !== UpdateTaskService::ACTION_INSTALL) {
            throw new UpdateVerificationException(UpdateErrorCode::INVALID_TRANSITION, 'action');
        }
        if (!in_array($task['status'] ?? null, [UpdateTaskService::STATUS_QUEUED, UpdateTaskService::STATUS_INSTALLING], true)) {
            throw new UpdateVerificationException(UpdateErrorCode::INVALID_TRANSITION, 'status');
        }
        $deadline = is_string($task['deadline'] ?? null) ? new DateTimeImmutable((string) $task['deadline']) : null;
        if ($deadline === null || $deadline <= $now) {
            throw new UpdateVerificationException(UpdateErrorCode::CANCELLED, 'deadline');
        }
        if (!is_string($task['manifest_envelope'] ?? null) || !is_string($task['channel'] ?? null)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'task envelope');
        }

        $stateRow = $this->state->get((string) $task['channel']);
        if ((int) ($stateRow['highest_sequence'] ?? 0) > (int) ($task['sequence'] ?? 0)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_REPLAYED);
        }

        $trustRoot = $this->trustRootFor((string) $task['channel'], $now);
        $manifest  = (new UpdateManifestVerifier($trustRoot))->verify(
            (string) $task['manifest_envelope'],
            (string) $task['channel'],
            new SiteState(
                $site->currentVersion,
                max(0, (int) ($task['sequence'] ?? 0) - 1),
                $site->schemaVersion,
                $site->phpVersion,
                $site->db,
                $site->web,
            ),
            $now,
        );

        if ($manifest->version               !== ($task['version'] ?? null)
            || $manifest->artifact['sha256'] !== ($task['artifact_sha256'] ?? null)
            || $manifest->manifestSha256     !== ($task['manifest_sha256'] ?? null)) {
            throw new UpdateVerificationException(UpdateErrorCode::ARTIFACT_HASH_MISMATCH, 'task/manifest mismatch');
        }

        $this->policy->decide($manifest, $autoInstallSecurity, $confirmedVersion, (int) ($task['requested_by'] ?? 0));

        return $manifest;
    }
}
