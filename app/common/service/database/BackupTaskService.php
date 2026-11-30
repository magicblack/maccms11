<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Db\BackupJob;
use app\common\job\Db\RestoreJob;
use think\facade\Db;
use think\facade\Queue;

/**
 * 数据库备份／还原任务登记 + 状态机（阶段 12「后台管理全集」计划任务包
 * 12D，v11 取舍 2/3/4）。真正的导出/还原由
 * `app\common\job\Db\BackupJob`/`RestoreJob`（队列 `db.backup`/
 * `db.restore`）执行，本类只做：登记任务行、投递队列、只读查询、状态机
 * 的条件更新（幂等，仿 `CollectRunService::completePage()` 的裁定）。
 *
 * 备份文件不落节点本地磁盘——`object_key`/`checksum`/`size_bytes` 描述的
 * 是对象存储里的文件位置，接口只登记任务并返回任务 id，不在请求内长跑。
 *
 * **独立审核返工**（P0-1，复核后定级 P1-1：队列重投导致备份/还原重复
 * 执行）：`queued -> running` 的条件更新只能防"重复首次执行"，防不住
 * "重投"——部署是单个 worker 进程串行消费（`deploy/docker-compose.yml`
 * 未配置多副本），think-queue at-least-once 语义下，一个任务出队后若
 * 既没有 `delete()` 也没有 `release()`（worker 进程被杀/容器重启/内存
 * 超限自退出），会在 `retry_after` 到期后被重启后的 worker 重新投递一次
 * ——此时状态已经是 `running`，如果只在 `attempts() === 1` 时检查状态，
 * 第二次投递会直接跳过检查、把整个任务重新执行一遍。
 *
 * **不需要心跳/租约机制**：单 worker 串行消费意味着不存在"上一个执行体
 * 还活着、这次重投跟它并发"的情形——重投时状态若还是 `running`，就一定
 * 是上一次执行异常终止了。`claim()` 因此只需要三态判断（见
 * `ClaimOutcome`），调用方按任务类型决定"安全重来一遍"（备份）还是
 * "直接判失败，交给人工"（还原——半途终止的还原可能已经改动了数据，
 * 盲目重跑会抹掉终止后产生的新数据）。详见
 * `docs/contracts/admin-database.md`「已知限制」节。
 */
final class BackupTaskService
{
    public const TYPE_BACKUP  = 0;
    public const TYPE_RESTORE = 1;

    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    /**
     * 长任务专用的队列连接（`config/queue.php` 的 `db` 连接）：`retry_after`
     * 是连接级配置，不能按队列覆盖，默认 `redis` 连接的 600 秒是给 8B 采集
     * 任务用的、不能改，所以给 `db.backup`/`db.restore` 单开一个连接，
     * 缩小"worker 终止到重投"这个窗口（纵深防御第二层，主防线是
     * `claim()`）。
     */
    private const QUEUE_CONNECTION = 'db';

    private const TABLE = 'db_backup_task';

    public function __construct(private readonly DatabaseTablesService $tablesService)
    {
    }

    /**
     * 登记一个备份任务并投递队列 `db.backup`。
     *
     * @param list<string>|null $tables
     *
     * @return array<string, mixed>
     */
    public function registerBackup(?array $tables = null): array
    {
        // ：照 v10 `Database::export($ids)` 只备份勾选的表；空/缺省 = 全部。表名必须是可备份表。
        if ($tables !== null && $tables !== []) {
            $tables = array_values(array_unique($tables));
            if (array_diff($tables, $this->tablesService->backupableTableNames()) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('database.backup_tables_invalid'));
            }
        } else {
            $tables = null;
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'type'       => self::TYPE_BACKUP,
            'tables'     => $tables === null ? null : json_encode($tables, JSON_THROW_ON_ERROR),
            'status'     => self::STATUS_QUEUED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Queue::connection(self::QUEUE_CONNECTION)->push(BackupJob::class, ['task_id' => $id], 'db.backup');

        return $this->detail($id);
    }

    /**
     * 登记一次还原：先校验目标备份存在、状态为 `done`，且请求体携带的
     * 校验和与服务端记录一致（v11 取舍 4：还原是破坏性操作，二次确认）。
     * 校验和不一致直接 422，不创建任何任务行、不改动任何数据。
     *
     * @return array<string, mixed>
     */
    public function requestRestore(int $backupId, string $checksum): array
    {
        $backup = Db::name(self::TABLE)->where('id', $backupId)->where('type', self::TYPE_BACKUP)->find();
        if ($backup === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $backup['status'] !== self::STATUS_DONE || !is_string($backup['checksum'])) {
            throw new ApiException(ErrorCode::DbBackupNotReady);
        }

        if (!hash_equals((string) $backup['checksum'], $checksum)) {
            throw new ApiException(ErrorCode::DbRestoreChecksumMismatch);
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'type'             => self::TYPE_RESTORE,
            'status'           => self::STATUS_QUEUED,
            'source_backup_id' => $backupId,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);

        Queue::connection(self::QUEUE_CONNECTION)->push(RestoreJob::class, ['task_id' => $id, 'source_backup_id' => $backupId], 'db.restore');

        return $this->detail($id);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name(self::TABLE)->where('type', self::TYPE_BACKUP);
        $total = (clone $query)->count();

        $rows = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findOrFail($id));
    }

    /**
     * 只允许删除备份任务（不含还原任务），且不允许删除正在处理中的任务。
     * 已上传对象存储的产物一并删除；对象存储删除失败时记警告日志但仍删除
     * 任务行——保留一行指向已经删不掉的对象的任务记录对运维没有意义，
     * 孤儿对象清理是运维层面的存储用量问题，不是数据一致性问题。
     */
    public function delete(int $id): void
    {
        $row = Db::name(self::TABLE)->where('id', $id)->where('type', self::TYPE_BACKUP)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $row['status'] === self::STATUS_RUNNING) {
            throw new ApiException(ErrorCode::DbBackupNotReady);
        }

        if (is_string($row['object_key']) && $row['object_key'] !== '') {
            // ：多卷备份逐卷删除。
            foreach (BackupVolumeKeys::keys($row['object_key'], (int) ($row['volumes'] ?? 1)) as $key) {
                try {
                    \think\facade\Filesystem::disk('s3')->delete($key);
                } catch (\Throwable $e) {
                    \think\facade\Log::record('数据库备份对象存储删除失败 id=' . $id . ' key=' . $key . '：' . $e->getMessage(), 'warning');
                }
            }
        }

        Db::name(self::TABLE)->where('id', $id)->delete();
    }

    /**
     * 队列消费前的状态转换：`queued` -> `running`。条件更新未生效（已经被
     * 另一次投递处理过，或任务不存在）返回 `false`，调用方应直接跳过。
     *
     * 只供"预备份"这种**不经过队列**、在同一次 `RestoreJob::fire()` 调用栈
     * 内同步执行、只会被尝试一次的子步骤使用——它不会被 think-queue
     * 重新投递。`BackupJob`/`RestoreJob` 本身对队列任务行的状态转换必须
     * 用 `claim()`，见该方法文档。
     */
    public function tryStart(int $id): bool
    {
        $affected = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        return $affected > 0;
    }

    /**
     * 队列任务出队时的裁决：**任何 `$job->attempts()` 取值都必须调用它**，
     * 不能只在首次投递时检查状态（独立审核返工，见类注释）。
     *
     * - 任务是 `queued`：转成 `running`，返回 `ClaimedFresh`，正常执行。
     * - 任务是 `running`：上一次执行没有正常结束（worker 被杀/重启），
     *   返回 `RecoveredFromCrash`，调用方按任务类型决定后续处理。
     * - 任务是 `done`/`failed`，或行已经不存在：返回 `AlreadyFinished`。
     */
    public function claim(int $id): ClaimOutcome
    {
        $now = date('Y-m-d H:i:s');

        $affected = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => $now, 'updated_at' => $now]);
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
     * `claim()` 返回 `RecoveredFromCrash` 时，`BackupJob` 用它显式确认
     * "确实要重来一遍"并刷新 `started_at`——不是"什么都不检查就重跑"，
     * 而是走一次条件更新（`WHERE status=running`）留痕。`RestoreJob`
     * **不调用这个方法**：还原绝不自动重跑，见类文档。
     *
     * 不返回受影响行数给调用方做分支判断：MySQL 的 `UPDATE` 默认按"是否
     * 真的改变了某个列的值"计数受影响行数，而不是"WHERE 是否匹配到行"
     * ——如果这次调用恰好落在与 `started_at` 原值相同的那一秒（这里只有
     * 两个字段都是时间戳，很容易发生），即使 WHERE 确实匹配到了那一行，
     * 受影响行数也会是 0，不能用它判断"是否需要重来一遍"。这里只需要
     * "尽力刷新留痕"，调用方是否继续执行由 `claim()` 已经给出的
     * `RecoveredFromCrash` 结果决定，不依赖这次条件更新的返回值。
     */
    public function restartAfterCrash(int $id): void
    {
        Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_RUNNING)
            ->update(['started_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 任务执行过程中遇到可重试的瞬时错误（对象存储抖动），主动调用
     * `$job->release()` 重新排队前，先把状态从 `running` 撤回 `queued`。
     *
     * 这条**不是**给"worker 终止后的重投"用的（那种情况状态本来就该停在
     * `running`，让 `claim()` 判定为 `RecoveredFromCrash`）——这里是执行体
     * 自己还活着、主动决定"这次瞬时错误我知道，我马上会重试"，用状态
     * 把这个区别显式标记出来：重置回 `queued` 之后，`release()` 排出的
     * 下一次投递会走 `claim()` 的 `ClaimedFresh` 分支，被正确识别成
     * "这是一次正常的自我重试"而不是"上一次执行异常终止"。
     */
    public function resetForRetry(int $id): void
    {
        Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_RUNNING)
            ->update(['status' => self::STATUS_QUEUED, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * @param array{tables?: int, rows?: int, checksum?: string, size_bytes?: int, object_key?: string, volumes?: int} $extra
     */
    public function markDone(int $id, array $extra = []): void
    {
        $data = array_intersect_key($extra, array_flip(['tables', 'rows', 'checksum', 'size_bytes', 'object_key', 'volumes']));
        if (array_key_exists('tables', $data)) {
            $data['table_count'] = $data['tables'];
            unset($data['tables']);
        }
        if (array_key_exists('rows', $data)) {
            $data['row_count'] = $data['rows'];
            unset($data['rows']);
        }

        $data['status']      = self::STATUS_DONE;
        $data['finished_at'] = date('Y-m-d H:i:s');
        $data['updated_at']  = date('Y-m-d H:i:s');

        Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)->update($data);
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
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
    }

    public function linkPreBackup(int $restoreTaskId, int $preBackupId): void
    {
        Db::name(self::TABLE)->where('id', $restoreTaskId)->update([
            'pre_backup_id' => $preBackupId,
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 创建一个 `type=backup` 的任务行但不投递队列——供 `RestoreJob` 在
     * 还原前同步执行"预备份"时使用（预备份必须在还原真正动数据之前完成，
     * 不能走异步队列排队等待，否则失去了"失败即中止还原"的时序保证）。
     */
    public function createBackupRow(): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Db::name(self::TABLE)->insertGetId([
            'type'       => self::TYPE_BACKUP,
            'status'     => self::STATUS_QUEUED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        return $this->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'     => (int) $row['id'],
            'type'   => (int) $row['type'] === self::TYPE_RESTORE ? 'restore' : 'backup',
            'status' => match ((int) $row['status']) {
                self::STATUS_QUEUED  => 'queued',
                self::STATUS_RUNNING => 'running',
                self::STATUS_DONE    => 'done',
                self::STATUS_FAILED  => 'failed',
                default              => 'unknown',
            },
            'source_backup_id' => $row['source_backup_id'] !== null ? (int) $row['source_backup_id'] : null,
            'pre_backup_id'    => $row['pre_backup_id']    !== null ? (int) $row['pre_backup_id'] : null,
            'size_bytes'       => $row['size_bytes']       !== null ? (int) $row['size_bytes'] : null,
            'volumes'          => (int) ($row['volumes'] ?? 1),
            'checksum'         => $row['checksum'],
            'table_count'      => $row['table_count'] !== null ? (int) $row['table_count'] : null,
            'tables'           => is_string($row['tables'] ?? null) ? json_decode($row['tables'], true) : null,
            'row_count'        => $row['row_count'] !== null ? (int) $row['row_count'] : null,
            'error_message'    => $row['error_message'],
            'created_at'       => $row['created_at'],
            'started_at'       => $row['started_at'],
            'finished_at'      => $row['finished_at'],
        ];
    }
}
