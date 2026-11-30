<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;
use DateTimeZone;
use think\db\PDOConnection;
use think\facade\Db;

/**
 * 官方更新的站点状态（协议 §10.2，）。
 *
 * 全部落共享 MySQL：多节点读到同一份；不写节点本地磁盘。每通道一行，防重放用
 * `highest_sequence`，信任根已见值用 `trust_issued_at`，站点安装授权用 `auto_install_security`。
 */
final class UpdateStateService
{
    private const CHANNELS = ['stable', 'security'];

    public function __construct(private readonly UpdateAuditService $audit = new UpdateAuditService())
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $channel): array
    {
        $this->assertChannel($channel);
        $row = Db::name('update_site_state')->where('channel', $channel)->find();
        if (is_array($row)) {
            return $row;
        }
        $now = date('Y-m-d H:i:s');
        // ：站点安装授权出厂 true（作者 2026-11-05 决定），新建通道行与配置默认值一致；
        // 站长关闭时 `setPolicy()` 会把两个通道都写回 0。
        self::connection()->execute(
            "INSERT IGNORE INTO `update_site_state` (`channel`, `highest_sequence`, `state`, `auto_install_security`, `updated_at`) VALUES (?, 0, 'idle', 1, ?)",
            [$channel, $now],
        );

        /** @var array<string, mixed> $created */
        $created = Db::name('update_site_state')->where('channel', $channel)->find();

        return $created;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function save(string $channel, array $fields): void
    {
        $this->assertChannel($channel);
        $allowed = [
            'highest_sequence', 'latest_version', 'latest_severity', 'latest_published_at', 'latest_expires_at',
            'manifest_sha256', 'trust_doc_sha256', 'trust_issued_at', 'state', 'staged_version', 'staged_sha256',
            'staged_at', 'install_task_id', 'last_checked_at', 'last_error', 'auto_install_security',
        ];
        $data = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $fields)) {
                $data[$key] = $fields[$key];
            }
        }
        if ($data === []) {
            return;
        }
        $data['updated_at'] = date('Y-m-d H:i:s');
        $this->get($channel);
        Db::name('update_site_state')->where('channel', $channel)->update($data);
    }

    public function recordManifest(VerifiedManifest $manifest, ?DateTimeImmutable $checkedAt = null): void
    {
        $state   = $this->get($manifest->channel);
        $highest = max((int) ($state['highest_sequence'] ?? 0), $manifest->sequence);
        $this->save($manifest->channel, [
            'highest_sequence'    => $highest,
            'latest_version'      => $manifest->version,
            'latest_severity'     => $manifest->severity,
            'latest_published_at' => self::toDb($manifest->publishedAt),
            'latest_expires_at'   => self::toDb($manifest->expiresAt),
            'manifest_sha256'     => $manifest->manifestSha256,
            'state'               => 'available',
            'last_checked_at'     => self::format($checkedAt ?? self::nowUtc()),
            'last_error'          => null,
        ]);
    }

    public function recordTrust(TrustRoot $root): void
    {
        foreach (self::CHANNELS as $channel) {
            $state = $this->get($channel);
            $seen  = is_string($state['trust_issued_at'] ?? null) ? strtotime((string) $state['trust_issued_at']) : 0;
            if ($root->issuedAt->getTimestamp() >= $seen) {
                $this->save($channel, [
                    'trust_doc_sha256' => $root->documentSha256,
                    'trust_issued_at'  => self::format($root->issuedAt),
                ]);
            }
        }
    }

    public function trustIssuedAt(string $channel): ?DateTimeImmutable
    {
        $state = $this->get($channel);
        $raw   = $state['trust_issued_at'] ?? null;

        return is_string($raw) && $raw !== '' ? new DateTimeImmutable($raw) : null;
    }

    public function policyEnabled(): bool
    {
        foreach (self::CHANNELS as $channel) {
            if ((int) ($this->get($channel)['auto_install_security'] ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }

    public function setPolicy(bool $enabled, string $actor): void
    {
        foreach (self::CHANNELS as $channel) {
            $this->save($channel, ['auto_install_security' => $enabled ? 1 : 0]);
        }
        $this->audit->record('update.policy.change', $actor, 'success', null, null, null, null);
    }

    public static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    public static function toDb(string $rfc3339): ?string
    {
        $parsed = ProtocolCodec::parseTimestamp($rfc3339);

        return $parsed === null ? null : self::format($parsed);
    }

    private static function connection(): PDOConnection
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return ProtocolCodec::nowUtc();
    }

    private function assertChannel(string $channel): void
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'channel');
        }
    }
}
