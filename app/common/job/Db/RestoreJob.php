<?php

declare(strict_types=1);

namespace app\common\job\Db;

use app\common\service\database\BackupExecutionService;
use app\common\service\database\BackupTaskService;
use app\common\service\database\BackupVolumeKeys;
use app\common\service\database\ClaimOutcome;
use app\common\service\database\DbRestoreExecutor;
use app\common\service\database\DbRestoreExecutorInterface;
use app\common\service\database\ObjectStorageErrorClassifier;
use app\common\service\http\NetworkErrorKind;
use RuntimeException;
use think\facade\Filesystem;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 数据库还原任务（队列 `db.restore`，阶段 12「后台管理全集」计划任务包
 * 12D，v11 取舍 3/4；独立审核返工）。还原是破坏性操作，出队后先确保有
 * 一份成功的预备份，再进入"下载目标备份 → 校验和比对 → 执行还原"。
 *
 * **返工前的缺陷**：原实现只在 `$job->attempts() === 1` 时
 * `tryStart()`/做预备份，重投时靠"状态是不是 running"这个检查放行——但
 * 状态本来就是 `running`（第一次投递已经设过），检查必然通过，于是重投
 * 会再执行一次真正的 `restore()`。触发条件（复核修正）：单 worker 进程
 * 串行消费，触发前提是**上一个 worker 进程终止**——半途终止的还原可能
 * 已经把库改成了中间状态（或者已经换入完毕，只是还没来得及
 * `markDone()`），此时站点已经恢复服务、用户和系统会继续写入新数据；
 * `retry_after` 到期后重启的 worker 把它移回队列重新投递，原实现会
 * **再执行一次完整还原，把这个窗口内产生的所有新数据全部抹掉**——而且
 * 运维完全看不出发生了什么，任务列表里只会看到一次还原记录。这是数据
 * 丢失，不是单纯的资源浪费。
 *
 * **裁定：还原绝不自动重跑**。任何 `$job->attempts()` 取值都先
 * `claim()`（见 `BackupTaskService::claim()`）：
 * - `AlreadyFinished`：任务已经结束或不存在，`delete()` 退出。
 * - `ClaimedFresh`：正常首次执行（或"执行体自己还活着、主动
 *   `resetForRetry()` 之后的自我重试"，见下）。
 * - `RecoveredFromCrash`：上一次执行异常终止。**直接 `markFailed()` +
 *   `delete()`，不执行任何真正的还原逻辑**——把"半途终止后库到底处于
 *   什么状态"这个判断交给人工核实，而不是盲目重跑抹掉数据。
 *   `error_message` 写清原因，`docs/contracts/admin-database.md`
 *   「已知限制」节写明运维应该怎么核实、怎么重新发起还原。
 *
 *   （P1-1 的临时表名 + `RENAME TABLE` 原子换入方案让这个判断更有底气：
 *   半途终止时原表大概率还在——只有临时表/换出的旧表残留，不是"原表已经
 *   消失或变成空表"那种更难收拾的局面，见 `DbRestoreExecutor` 文档。）
 *
 * 对象存储抖动（下载/还原阶段的瞬时网络错误）在尝试次数未达上限时
 * `release()` 重试前，用 `resetForRetry()` 把状态从 `running` 撤回
 * `queued`——这是执行体自己还活着、主动决定重试，不是"上一次执行异常
 * 终止"，下一次投递会走 `claim()` 的 `ClaimedFresh` 分支正常继续。
 * `ensurePreBackup()` 做成幂等（已有成功预备份就跳过）正是为了配合这种
 * 自我重试：不会因为下载阶段的一次网络抖动就重做一遍已经成功的预备份。
 * 校验和不符/备份内容格式损坏（数据类错误）立即失败，不重试——
 * `ObjectStorageErrorClassifier::classify()` 对普通 `RuntimeException`
 * 返回 `null`，自然落入"不可重试"分支。
 */
final class RestoreJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    /**
     * `$restoreExecutor` 用默认值而不是容器接口绑定，理由同
     * `BackupExecutionService::$dumpWriter`。
     */
    public function __construct(
        private readonly BackupTaskService $taskService,
        private readonly BackupExecutionService $execution,
        private readonly DbRestoreExecutorInterface $restoreExecutor = new DbRestoreExecutor(),
    ) {
    }

    /**
     * @param array{task_id: int, source_backup_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId   = (int) $data['task_id'];
        $backupId = (int) $data['source_backup_id'];

        $claim = $this->taskService->claim($taskId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            $message = '上一次还原执行异常终止（worker 被杀/重启），为避免抹掉终止后产生的新数据，'
                . '本次不自动重试；请人工确认当前数据库状态后重新发起还原';
            Log::record("db.restore task_id={$taskId} {$message}", 'warning');
            $this->taskService->markFailed($taskId, $message);
            $job->delete();

            return;
        }

        if (!$this->ensurePreBackup($taskId)) {
            $job->delete();

            return;
        }

        $tempPath = $this->tempPath($taskId);
        $dir      = dirname($tempPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->taskService->markFailed($taskId, '无法创建还原临时目录：' . $dir);
            $job->delete();

            return;
        }

        try {
            $backup = $this->taskService->findRaw($backupId);
            // ：照 v10 还原顺序逐卷下载，`.gz` 卷解压，拼回整份内容再校验与还原。
            $this->downloadVolumesToLocal(BackupVolumeKeys::keys((string) $backup['object_key'], (int) ($backup['volumes'] ?? 1)), $tempPath);

            $checksum = hash_file('sha256', $tempPath);
            if ($checksum === false || !hash_equals((string) $backup['checksum'], $checksum)) {
                throw new RuntimeException('对象存储中的备份文件校验和与登记值不一致（内容可能已损坏）');
            }

            $result = $this->restoreExecutor->restore($tempPath);
            $this->taskService->markDone($taskId, $result);
            $job->delete();
        } catch (Throwable $e) {
            $kind      = ObjectStorageErrorClassifier::classify($e);
            $retryable = in_array($kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("db.restore task_id={$taskId} 对象存储抖动将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $this->taskService->resetForRetry($taskId);
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            Log::record("db.restore task_id={$taskId} 失败：" . $e->getMessage(), 'warning');
            $this->taskService->markFailed($taskId, $e->getMessage());
            $job->delete();
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * 确保还原任务有一份成功的预备份，幂等（服务于"网络抖动自我重试"，
     * 见类文档）：
     * - 已经关联一份 `status=done` 的预备份：直接返回 `true`，不重做。
     * - 没有关联过预备份，或关联的那份是 `failed`：重新做一份。
     *
     * 预备份失败时已经把预备份行与还原任务行都标记为 `failed` 并写好
     * `error_message`，调用方应立即结束任务（不重试、不会执行任何真正的
     * 数据还原操作）。
     */
    private function ensurePreBackup(int $restoreTaskId): bool
    {
        $task                = $this->taskService->findRaw($restoreTaskId);
        $existingPreBackupId = $task['pre_backup_id'] !== null ? (int) $task['pre_backup_id'] : null;

        if ($existingPreBackupId !== null) {
            $existing = $this->taskService->findRaw($existingPreBackupId);
            if ((int) $existing['status'] === BackupTaskService::STATUS_DONE) {
                return true;
            }
        }

        $preBackupId = $this->taskService->createBackupRow();
        $this->taskService->linkPreBackup($restoreTaskId, $preBackupId);
        $this->taskService->tryStart($preBackupId);

        try {
            $result = $this->execution->produce($preBackupId);
            $this->taskService->markDone($preBackupId, $result);

            return true;
        } catch (Throwable $e) {
            Log::record("db.restore task_id={$restoreTaskId} 预备份失败，还原已中止：" . $e->getMessage(), 'warning');
            $this->taskService->markFailed($preBackupId, $e->getMessage());
            $this->taskService->markFailed($restoreTaskId, '预备份失败，还原已中止：' . $e->getMessage());

            return false;
        }
    }

    /** @param list<string> $objectKeys 按卷号排序 */
    private function downloadVolumesToLocal(array $objectKeys, string $localPath): void
    {
        $local = fopen($localPath, 'wb');
        if ($local === false) {
            throw new RuntimeException('无法创建还原临时文件：' . $localPath);
        }

        try {
            foreach ($objectKeys as $objectKey) {
                $remote = Filesystem::disk('s3')->readStream($objectKey);
                try {
                    if (BackupVolumeKeys::isCompressed($objectKey)) {
                        // zlib.inflate 的 window=31 识别 gzip 头，流式解压，不把整卷读进内存。
                        $filter = stream_filter_append($remote, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
                        if ($filter === false) {
                            throw new RuntimeException('无法解压备份卷：' . $objectKey);
                        }
                    }
                    if (stream_copy_to_stream($remote, $local) === false) {
                        throw new RuntimeException('读取备份卷失败：' . $objectKey);
                    }
                } finally {
                    if (is_resource($remote)) {
                        fclose($remote);
                    }
                }
            }
        } finally {
            fclose($local);
        }
    }

    /**
     * 不用 `app()->getRuntimePath()`，理由同
     * `BackupExecutionService::tempPath()`。
     */
    private function tempPath(int $taskId): string
    {
        return app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'db-backup' . DIRECTORY_SEPARATOR . 'restore-' . $taskId . '.jsonl';
    }
}
