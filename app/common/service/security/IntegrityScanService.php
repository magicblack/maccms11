<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Integrity\ScanJob;
use app\common\service\database\ClaimOutcome;
use think\facade\Db;
use think\facade\Queue;

/**
 * 文件完整性异步扫描任务登记 + 状态机（阶段 18「安全巡检」计划任务包
 * 18K-A「A3 文件完整性」）。真正的遍历/哈希/比对在
 * {@see \app\common\job\Integrity\ScanJob}（队列 `integrity.scan`），
 * 本类只做：登记任务行、投递队列、只读查询、状态机的条件更新——与 12D
 * `BackupTaskService` 是同一种写法，`ClaimOutcome` 直接复用 12D 的枚举
 * （语义完全通用：queued/running 三态裁决与"任务类型是什么"无关，同
 * `QueueRegistry` 类文档记录的 `data.replace` 同一先例）。
 *
 * **崩溃恢复语义同 `BackupJob`，不同 `RestoreJob`**：扫描是只读比对，
 * 重新算一遍不会产生任何副作用、也不会因为"半途终止"而留下需要人工
 * 确认的中间状态，`ScanJob` 对 `ClaimOutcome::RecoveredFromCrash` 直接
 * "安全重来一遍"（见该类文档）。
 *
 * **必须异步的原因**：几千个文件（`vendor/` 纳入时上万）逐个算 sha256
 * 不能塞进一个 HTTP 请求生命周期，触发接口只登记任务、立即返回。
 *
 * **对象存储不可达时的降级（阶段 18Q 缺陷修复第 3 条）**：
 * `IntegrityManifestService::exists()`/`load()` 在对象存储不可达时抛
 * {@see IntegrityStorageUnreachableException}（不再是裸的 Flysystem/AWS/
 * Guzzle 异常）。本类分两种口径处理，不是统一转成同一个错误码：
 * - `trigger()`：转成 422 `integrity_storage_unreachable`——与"清单
 *   确实不存在"的 `integrity_manifest_missing` 区分开，两者对运维的
 *   指向完全不同（前者排查对象存储连通性，后者跑
 *   `php think integrity:manifest`）。
 * - `latest()`/`format()`：`manifestAvailableSafe()` 捕获后返回
 *   `false`，`manifest_available` 如实降级，不牵连响应里来自数据库的
 *   其它字段。
 */
final class IntegrityScanService
{
    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    public const CATEGORY_MODIFIED = 0;
    public const CATEGORY_MISSING  = 1;
    public const CATEGORY_EXTRA    = 2;

    private const TABLE        = 'integrity_scan';
    private const RESULT_TABLE = 'integrity_scan_result';

    public function __construct(
        private readonly IntegrityManifestService $manifestService,
    ) {
    }

    /**
     * 登记一次扫描任务并投递队列 `integrity.scan`。
     *
     * - 清单尚未生成（从未跑过 `php think integrity:manifest`）：直接拒绝
     *   422 `integrity_manifest_missing`，不创建任何任务行——"没有基线，
     *   无法比对"，不是"全部文件都是 extra"（计划原文明确要求这一点）。
     * - 已有一次扫描处于 `queued`/`running`：拒绝 422
     *   `integrity_scan_already_running`，避免同一时刻多个 `ScanJob`
     *   重复遍历磁盘。
     *
     * @return array<string, mixed>
     */
    public function trigger(?int $requestedBy): array
    {
        try {
            $manifestExists = $this->manifestService->exists();
        } catch (IntegrityStorageUnreachableException) {
            throw new ApiException(ErrorCode::IntegrityStorageUnreachable);
        }

        if (!$manifestExists) {
            throw new ApiException(ErrorCode::IntegrityManifestMissing);
        }

        $running = Db::name(self::TABLE)->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])->count();
        if ($running > 0) {
            throw new ApiException(ErrorCode::IntegrityScanAlreadyRunning);
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'status'       => self::STATUS_QUEUED,
            'requested_by' => $requestedBy,
            'created_at'   => $now,
        ]);

        Queue::push(ScanJob::class, ['scan_id' => $id], 'integrity.scan');

        return $this->detail($id);
    }

    /**
     * 最近一次扫描的详情（含差异行）；从未扫描过时返回 `never_scanned`
     * 状态壳，`manifest_available` 仍然如实反映清单是否已生成——两件事
     * 独立："扫描过没有" 与 "有没有基线可扫"。
     *
     * @return array<string, mixed>
     */
    public function latest(): array
    {
        $row = Db::name(self::TABLE)->order('id', 'desc')->find();
        if ($row === null) {
            return [
                'status'                => 'never_scanned',
                'manifest_available'    => $this->manifestAvailableSafe(),
                'manifest_generated_at' => null,
                'include_vendor'        => null,
                'manifest_file_count'   => null,
                'scanned_file_count'    => null,
                'modified_count'        => null,
                'missing_count'         => null,
                'extra_count'           => null,
                'error_message'         => null,
                'created_at'            => null,
                'started_at'            => null,
                'finished_at'           => null,
                'modified'              => [],
                'missing'               => [],
                'extra'                 => [],
            ];
        }

        return $this->format($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * 队列任务出队时的裁决，写法与 `BackupTaskService::claim()` 一致。
     */
    public function claim(int $id): ClaimOutcome
    {
        $now = date('Y-m-d H:i:s');

        $affected = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => $now]);
        if ($affected > 0) {
            return ClaimOutcome::ClaimedFresh;
        }

        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null || (int) $row['status'] !== self::STATUS_RUNNING) {
            return ClaimOutcome::AlreadyFinished;
        }

        return ClaimOutcome::RecoveredFromCrash;
    }

    /**
     * `claim()` 返回 `RecoveredFromCrash` 时用它刷新 `started_at` 留痕，
     * 语义同 `BackupTaskService::restartAfterCrash()`。
     */
    public function restartAfterCrash(int $id): void
    {
        Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)
            ->update(['started_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 扫描完成：清掉本任务旧的差异行（`RecoveredFromCrash` 重跑时可能已
     * 写过一部分）、写入本次差异、落三类计数、标记 `done`。
     *
     * @param array<string, string> $manifestFiles 清单里的 path=>sha256
     * @param array<string, string> $localFiles    本地实测的 path=>sha256
     */
    public function complete(int $id, string $manifestGeneratedAt, bool $includeVendor, array $manifestFiles, array $localFiles): void
    {
        Db::name(self::RESULT_TABLE)->where('scan_id', $id)->delete();

        $now  = date('Y-m-d H:i:s');
        $rows = [];

        foreach ($manifestFiles as $path => $expectedHash) {
            if (!array_key_exists($path, $localFiles)) {
                $rows[] = [$id, self::CATEGORY_MISSING, $path, $expectedHash, null, $now];

                continue;
            }

            if (!hash_equals($expectedHash, $localFiles[$path])) {
                $rows[] = [$id, self::CATEGORY_MODIFIED, $path, $expectedHash, $localFiles[$path], $now];
            }
        }

        foreach ($localFiles as $path => $actualHash) {
            if (!array_key_exists($path, $manifestFiles)) {
                $rows[] = [$id, self::CATEGORY_EXTRA, $path, null, $actualHash, $now];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Db::name(self::RESULT_TABLE)->insertAll(array_map(
                static fn (array $r): array => [
                    'scan_id'         => $r[0],
                    'category'        => $r[1],
                    'path'            => $r[2],
                    'expected_sha256' => $r[3],
                    'actual_sha256'   => $r[4],
                    'created_at'      => $r[5],
                ],
                $chunk,
            ));
        }

        $counts = ['modified' => 0, 'missing' => 0, 'extra' => 0];
        foreach ($rows as $r) {
            $counts[match ($r[1]) {
                self::CATEGORY_MODIFIED => 'modified',
                self::CATEGORY_MISSING  => 'missing',
                default                 => 'extra',
            }]++;
        }

        Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)->update([
            'status'                => self::STATUS_DONE,
            'manifest_generated_at' => $manifestGeneratedAt !== '' ? $manifestGeneratedAt : null,
            'include_vendor'        => $includeVendor ? 1 : 0,
            'manifest_file_count'   => count($manifestFiles),
            'scanned_file_count'    => count($localFiles),
            'modified_count'        => $counts['modified'],
            'missing_count'         => $counts['missing'],
            'extra_count'           => $counts['extra'],
            'finished_at'           => $now,
        ]);
    }

    /**
     * `manifest_available` 的只读展示口径（阶段 18Q 缺陷修复第 3 条）：
     * 对象存储不可达时降级为 `false`，不让 GET 端点因为这一个展示字段
     * 算不出来就整体 500——`status`/差异明细等其余字段来自数据库，与
     * 对象存储是否可达无关，不应该被牵连。
     */
    private function manifestAvailableSafe(): bool
    {
        try {
            return $this->manifestService->exists();
        } catch (IntegrityStorageUnreachableException) {
            return false;
        }
    }

    public function markFailed(int $id, string $message): void
    {
        Db::name(self::TABLE)
            ->where('id', $id)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])
            ->update([
                'error_message' => $message,
                'status'        => self::STATUS_FAILED,
                'finished_at'   => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $id     = (int) $row['id'];
        $status = match ((int) $row['status']) {
            self::STATUS_QUEUED  => 'queued',
            self::STATUS_RUNNING => 'running',
            self::STATUS_DONE    => 'done',
            self::STATUS_FAILED  => 'failed',
            default              => 'unknown',
        };

        $results = Db::name(self::RESULT_TABLE)->where('scan_id', $id)->order('id', 'asc')->select()->toArray();

        $buckets = ['modified' => [], 'missing' => [], 'extra' => []];
        foreach ($results as $r) {
            $entry = [
                'path'            => (string) $r['path'],
                'expected_sha256' => $r['expected_sha256'],
                'actual_sha256'   => $r['actual_sha256'],
            ];
            $buckets[match ((int) $r['category']) {
                self::CATEGORY_MODIFIED => 'modified',
                self::CATEGORY_MISSING  => 'missing',
                default                 => 'extra',
            }][] = $entry;
        }

        return [
            'id'                    => $id,
            'status'                => $status,
            'manifest_available'    => $this->manifestAvailableSafe(),
            'manifest_generated_at' => $row['manifest_generated_at'],
            'include_vendor'        => $row['include_vendor']      !== null ? (bool) $row['include_vendor'] : null,
            'manifest_file_count'   => $row['manifest_file_count'] !== null ? (int) $row['manifest_file_count'] : null,
            'scanned_file_count'    => $row['scanned_file_count']  !== null ? (int) $row['scanned_file_count'] : null,
            'modified_count'        => $row['modified_count']      !== null ? (int) $row['modified_count'] : null,
            'missing_count'         => $row['missing_count']       !== null ? (int) $row['missing_count'] : null,
            'extra_count'           => $row['extra_count']         !== null ? (int) $row['extra_count'] : null,
            'error_message'         => $row['error_message'],
            'created_at'            => $row['created_at'],
            'started_at'            => $row['started_at'],
            'finished_at'           => $row['finished_at'],
            'modified'              => $buckets['modified'],
            'missing'               => $buckets['missing'],
            'extra'                 => $buckets['extra'],
        ];
    }
}
