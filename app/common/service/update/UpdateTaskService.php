<?php

declare(strict_types=1);

namespace app\common\service\update;

use DateTimeImmutable;
use DateTimeZone;
use think\db\PDOConnection;
use think\facade\Db;
use Throwable;

/**
 * 官方更新的受限任务与站点级互斥（协议 §10、§11.2、§12.3，）。
 *
 * - 只接收 §11.2 白名单字段；`task_id/nonce/manifest_envelope` 均由服务端生成或从已验签结果派生。
 * - `(action, channel, version)` 唯一：重复提交返回已有任务（幂等），不会产生第二次执行。
 * - `claimNext()` 在事务里锁住 `update_site_state` 全部行并检查是否已有在途安装，保证站点级一次只装一个版本；
 *   抢任务本身用 `FOR UPDATE SKIP LOCKED`，多执行器并发只有一个能拿到同一行。
 * - 状态迁移按 §10.1 校验，非法迁移抛 `update_invalid_transition`；所有迁移写 `update_audit`。
 */
final class UpdateTaskService
{
    public const ACTION_INSTALL  = 'install';
    public const ACTION_CANCEL   = 'cancel';
    public const ACTION_ROLLBACK = 'rollback';

    public const STATUS_QUEUED           = 'queued';
    public const STATUS_INSTALLING       = 'installing';
    public const STATUS_INSTALLED        = 'installed';
    public const STATUS_INSTALL_FAILED   = 'install_failed';
    public const STATUS_CANCEL_REQUESTED = 'cancel_requested';
    public const STATUS_CANCELLED        = 'cancelled';
    public const STATUS_ROLLED_BACK      = 'rolled_back';

    /** 同一版本自动重试的上限：达到后不再自动重试，管理员手动仍可继续。 */
    public const MAX_AUTO_ATTEMPTS = 3;

    private const ACTIONS          = [self::ACTION_INSTALL, self::ACTION_CANCEL, self::ACTION_ROLLBACK];
    private const CHANNELS         = ['stable', 'security'];
    private const VERSION_PATTERN  = '/\A[0-9][0-9A-Za-z._+-]{0,63}\z/';
    private const SHA_PATTERN      = '/\A[0-9a-f]{64}\z/';
    private const TASK_ID_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        self::STATUS_QUEUED           => [self::STATUS_INSTALLING, self::STATUS_CANCELLED],
        self::STATUS_INSTALLING       => [self::STATUS_INSTALLED, self::STATUS_INSTALL_FAILED, self::STATUS_CANCEL_REQUESTED],
        self::STATUS_CANCEL_REQUESTED => [self::STATUS_CANCELLED, self::STATUS_INSTALLED, self::STATUS_INSTALL_FAILED],
        self::STATUS_INSTALLED        => [self::STATUS_ROLLED_BACK],
        // `install_failed -> queued` 只走 `requeueFailed()`（协议 §18.5 的自动重试闸），其它入口仍不允许。
        self::STATUS_INSTALL_FAILED => [self::STATUS_ROLLED_BACK, self::STATUS_QUEUED],
        self::STATUS_CANCELLED      => [],
        self::STATUS_ROLLED_BACK    => [],
    ];

    public function __construct(private readonly UpdateAuditService $audit = new UpdateAuditService())
    {
    }

    /**
     * @return array<string, mixed> 已有或新建的任务行；重复提交返回已有行
     */
    public function create(
        string $action,
        string $channel,
        string $version,
        string $artifactSha256,
        string $manifestSha256,
        string $manifestEnvelope,
        int $sequence,
        int $requestedBy,
        DateTimeImmutable $deadline,
        string $actor,
    ): array {
        if (!in_array($action, self::ACTIONS, true)
            || !in_array($channel, self::CHANNELS, true)
            || preg_match(self::VERSION_PATTERN, $version)    !== 1
            || preg_match(self::SHA_PATTERN, $artifactSha256) !== 1
            || preg_match(self::SHA_PATTERN, $manifestSha256) !== 1
            || $sequence < 1
            || $manifestEnvelope === ''
            || strlen($manifestEnvelope) > 131072
            || $deadline <= new DateTimeImmutable('now')) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'task fields');
        }

        $existing = $this->findByVersion($action, $channel, $version);
        if ($existing !== null) {
            return $existing;
        }

        $now  = date('Y-m-d H:i:s');
        $data = [
            'task_id'           => self::newTaskId(),
            'action'            => $action,
            'channel'           => $channel,
            'version'           => $version,
            'sequence'          => $sequence,
            'artifact_sha256'   => $artifactSha256,
            'manifest_sha256'   => $manifestSha256,
            'manifest_envelope' => $manifestEnvelope,
            'requested_by'      => $requestedBy,
            'deadline'          => self::format($deadline),
            'nonce'             => bin2hex(random_bytes(16)),
            'status'            => self::STATUS_QUEUED,
            'attempts'          => 0,
            'created_at'        => $now,
            'updated_at'        => $now,
        ];
        try {
            Db::name('update_task')->insert($data);
        } catch (Throwable $exception) {
            $again = $this->findByVersion($action, $channel, $version);
            if ($again !== null) {
                return $again;
            }
            throw $exception;
        }
        $this->audit->record('update.install.request', $actor, 'accepted', $data['task_id'], $version, $manifestSha256);

        /** @var array<string, mixed> $row */
        $row = Db::name('update_task')->where('task_id', $data['task_id'])->find();

        return $row;
    }

    /**
     * 取下一个排队任务并标记 installing；站点已有在途安装或队列为空返回 null。
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(string $executor, ?DateTimeImmutable $now = null): ?array
    {
        $nowString = self::format($now ?? new DateTimeImmutable());
        // 先确保两个通道行存在，事务里的 `FOR UPDATE` 才有确定的锁对象。
        // ：新建行按出厂值写 1（与 `UpdateStateService::get()` 一致）。
        foreach (self::CHANNELS as $channel) {
            self::connection()->execute(
                "INSERT IGNORE INTO `update_site_state` (`channel`, `highest_sequence`, `state`, `auto_install_security`, `updated_at`) VALUES (?, 0, 'idle', 1, ?)",
                [$channel, $nowString],
            );
        }

        return Db::transaction(function () use ($executor, $nowString): ?array {
            self::connection()->query('SELECT `channel` FROM `update_site_state` FOR UPDATE');
            $active = (int) Db::name('update_task')
                ->whereIn('status', [self::STATUS_INSTALLING, self::STATUS_CANCEL_REQUESTED])
                ->count();
            if ($active > 0) {
                return null;
            }
            /** @var list<array<string, mixed>> $rows */
            $rows = self::connection()->query(
                'SELECT * FROM `update_task` WHERE `status` = ? AND `deadline` >= ? ORDER BY `id` ASC LIMIT 1 FOR UPDATE SKIP LOCKED',
                [self::STATUS_QUEUED, $nowString],
            );
            if ($rows === []) {
                return null;
            }
            $row = $rows[0];
            $this->transition((string) $row['task_id'], (string) $row['status'], self::STATUS_INSTALLING, [
                'claimed_by'   => mb_substr($executor, 0, 64),
                'claimed_at'   => $nowString,
                'heartbeat_at' => $nowString,
                'updated_at'   => $nowString,
                'attempts'     => (int) $row['attempts'] + 1,
            ]);
            $this->audit->record('update.install.start', $executor, 'started', (string) $row['task_id'], (string) $row['version'], (string) $row['manifest_sha256']);

            /** @var array<string, mixed> $fresh */
            $fresh = Db::name('update_task')->where('task_id', (string) $row['task_id'])->find();

            return $fresh;
        });
    }

    public function heartbeat(string $taskId, string $executor): bool
    {
        $query = Db::name('update_task')
            ->where('task_id', $taskId)
            ->where('claimed_by', $executor)
            ->whereIn('status', [self::STATUS_INSTALLING, self::STATUS_CANCEL_REQUESTED]);
        if (!is_array($query->find())) {
            return false;
        }
        // 值可能在同一秒内不变（update 返回 0 行），因此以「任务存在且归属正确」为准。
        Db::name('update_task')
            ->where('task_id', $taskId)
            ->where('claimed_by', $executor)
            ->whereIn('status', [self::STATUS_INSTALLING, self::STATUS_CANCEL_REQUESTED])
            ->update(['heartbeat_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        return true;
    }

    public function finish(string $taskId, bool $success, ?string $errorCode, string $actor): void
    {
        $row = $this->requireTask($taskId);
        $this->transition($taskId, (string) $row['status'], $success ? self::STATUS_INSTALLED : self::STATUS_INSTALL_FAILED, [
            'error_code'  => $errorCode,
            'finished_at' => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        $this->audit->record(
            $success ? 'update.install.finish' : 'update.install.failed',
            $actor,
            $success ? 'success' : 'failed',
            $taskId,
            (string) $row['version'],
            (string) $row['manifest_sha256'],
            $errorCode,
        );
    }

    public function requestCancel(string $taskId, string $actor): string
    {
        $row    = $this->requireTask($taskId);
        $status = (string) $row['status'];
        if ($status === self::STATUS_QUEUED) {
            $this->transition($taskId, $status, self::STATUS_CANCELLED, [
                'finished_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $this->audit->record('update.cancel', $actor, 'success', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);
            $this->audit->record('update.install.finish', $actor, 'cancelled', $taskId, (string) $row['version'], (string) $row['manifest_sha256'], UpdateErrorCode::CANCELLED);

            return self::STATUS_CANCELLED;
        }
        if ($status === self::STATUS_INSTALLING) {
            $this->transition($taskId, $status, self::STATUS_CANCEL_REQUESTED, ['updated_at' => date('Y-m-d H:i:s')]);
            $this->audit->record('update.cancel', $actor, 'requested', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);

            return self::STATUS_CANCEL_REQUESTED;
        }
        throw new UpdateVerificationException(UpdateErrorCode::INVALID_TRANSITION, 'cancel');
    }

    public function acknowledgeCancel(string $taskId, string $actor): void
    {
        $row = $this->requireTask($taskId);
        $this->transition($taskId, (string) $row['status'], self::STATUS_CANCELLED, [
            'finished_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->audit->record('update.cancel', $actor, 'success', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);
    }

    public function markRolledBack(string $taskId, string $actor): void
    {
        $row = $this->requireTask($taskId);
        $this->transition($taskId, (string) $row['status'], self::STATUS_ROLLED_BACK, [
            'finished_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->audit->record('update.rollback', $actor, 'success', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);
    }

    /** 执行器心跳超时：把在途任务标成失败，避免永久占用站点互斥。 */
    public function failStale(int $timeoutSeconds = 600): int
    {
        $threshold = date('Y-m-d H:i:s', time() - $timeoutSeconds);
        $rows      = Db::name('update_task')
            ->whereIn('status', [self::STATUS_INSTALLING, self::STATUS_CANCEL_REQUESTED])
            ->where('heartbeat_at', '<', $threshold)
            ->select()
            ->toArray();
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $this->finish((string) $row['task_id'], false, 'update_executor_timeout', 'executor-reaper');
            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function requireTask(string $taskId): array
    {
        $row = Db::name('update_task')->where('task_id', $taskId)->find();
        if (!is_array($row)) {
            throw new UpdateVerificationException(UpdateErrorCode::INVALID_TRANSITION, 'task not found');
        }

        return $row;
    }

    /**
     * 自动重试闸：把失败过的同版本任务重新排队，最多 `$maxAttempts` 次。
     *
     * 只对 `install_failed` 生效：已装成功（`installed`）、在途（`queued`/`installing`/`cancel_requested`）
     * 都不动，返回 false。达到上限时写 `update.wake.retry_suppressed` 审计并保持 `install_failed`，
     * 管理员手动安装（`install()`）不经此闸，人工可以继续。
     */
    public function requeueFailed(string $taskId, int $maxAttempts, string $actor): bool
    {
        $row = $this->requireTask($taskId);
        if ((string) $row['status'] !== self::STATUS_INSTALL_FAILED) {
            return false;
        }
        $attempts = max(0, (int) ($row['attempts'] ?? 0));
        if ($attempts >= max(1, $maxAttempts)) {
            $this->audit->record('update.wake.retry_suppressed', mb_substr($actor, 0, 64), 'skipped', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);

            return false;
        }
        $now = date('Y-m-d H:i:s');
        $this->transition($taskId, self::STATUS_INSTALL_FAILED, self::STATUS_QUEUED, [
            'deadline'     => self::format((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 hours')),
            'error_code'   => null,
            'claimed_by'   => null,
            'claimed_at'   => null,
            'heartbeat_at' => null,
            'finished_at'  => null,
            'updated_at'   => $now,
        ]);
        $this->audit->record('update.wake.retry', mb_substr($actor, 0, 64), 'accepted', $taskId, (string) $row['version'], (string) $row['manifest_sha256']);

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByVersion(string $action, string $channel, string $version): ?array
    {
        $row = Db::name('update_task')
            ->where('action', $action)
            ->where('channel', $channel)
            ->where('version', $version)
            ->find();

        return is_array($row) ? $row : null;
    }

    /**
     * 最近一次**自动**安装成功的记录。
     *
     * 自动安装由 scheduler 发起，`requested_by=0`；管理员手动确认的任务 `requested_by>0` 不计入。
     * 只读查询 `update_task`（审计事件仍按协议 §12.3 落在 `update_audit`），不改任何写路径。
     *
     * @return array{version: string, installed_at: ?string, task_id: string}|null
     */
    public function lastAutoInstalled(): ?array
    {
        $row = Db::name('update_task')
            ->where('action', self::ACTION_INSTALL)
            ->where('requested_by', 0)
            ->where('status', self::STATUS_INSTALLED)
            ->order('finished_at', 'desc')
            ->order('id', 'desc')
            ->find();
        if (!is_array($row)) {
            return null;
        }

        return [
            'version'      => (string) $row['version'],
            'installed_at' => is_string($row['finished_at'] ?? null) ? $row['finished_at'] : null,
            'task_id'      => (string) $row['task_id'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 20): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = Db::name('update_task')->order('id', 'desc')->limit(max(1, min(100, $limit)))->select()->toArray();

        return $rows;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function transition(string $taskId, string $from, string $to, array $fields): void
    {
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new UpdateVerificationException(UpdateErrorCode::INVALID_TRANSITION, $from . '->' . $to);
        }
        Db::name('update_task')->where('task_id', $taskId)->where('status', $from)->update($fields + ['status' => $to]);
    }

    private static function connection(): PDOConnection
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    public static function newTaskId(): string
    {
        $milliseconds = (int) floor(microtime(true) * 1000);
        $bytes        = substr(pack('J', $milliseconds), 2, 6) . random_bytes(10);
        $bits         = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $id = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                break;
            }
            $id .= self::TASK_ID_ALPHABET[((int) bindec($chunk)) % 32];
        }

        return substr(str_pad($id, 26, '0', STR_PAD_LEFT), -26);
    }

    private static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }
}
