<?php

declare(strict_types=1);

namespace app\common\job\Db;

use app\common\service\database\BackupExecutionService;
use app\common\service\database\BackupTaskService;
use app\common\service\database\ClaimOutcome;
use app\common\service\database\ObjectStorageErrorClassifier;
use app\common\service\http\NetworkErrorKind;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 数据库备份任务（队列 `db.backup`，阶段 12「后台管理全集」计划任务包
 * 12D，v11 取舍 2/3；独立审核返工）：整库导出 → 上传对象存储 → 落校验和/
 * 大小/行数。
 *
 * **返工前的缺陷**：原实现只在 `$job->attempts() === 1` 时做
 * `queued -> running` 的条件更新，重投（`attempts() > 1`）时整个条件
 * 短路为 `false`，跳过全部状态检查直接执行。触发条件（复核修正）：部署
 * 是单个 worker 进程串行消费（`deploy/docker-compose.yml` 未配置多副本），
 * 触发前提是**上一个 worker 进程终止**（容器重启/重新部署、内存超限
 * 自退出、宿主 OOM）——这在生产是常规事件，不是罕见故障。worker 一死，
 * 任务既没 `delete()` 也没 `release()`，状态卡在 `running`，`retry_after`
 * 到期后，重启后的 worker 首次 `pop()` 就会把它移回队列重新投递
 * （`attempts()=2`），原实现直接跳过检查、把整个备份重新执行一遍。
 *
 * 现在改为**任何 `$job->attempts()` 取值都先 `claim()`**（见
 * `BackupTaskService::claim()`），不再用 `attempts()` 分支判断是否需要
 * 检查状态：
 * - `AlreadyFinished`：任务已经结束或不存在，`delete()` 退出。
 * - `ClaimedFresh`：正常首次执行。
 * - `RecoveredFromCrash`：上一次执行异常终止——对备份来说**安全重来
 *   一遍**（`produce()` 每次都是从零重新导出、上传到同一个确定性的
 *   `object_key`，天然幂等），但不是"什么都不检查就重跑"，而是先调用
 *   `restartAfterCrash()` 显式确认并刷新 `started_at` 留痕。
 *
 * 对象存储抖动（`ObjectStorageErrorClassifier` 分类为 `Timeout`/
 * `ServerError`/`ConnectionFailed`）在尝试次数未达上限时 `release()`
 * 重试前，先用 `resetForRetry()` 把状态从 `running` 撤回 `queued`——
 * 这是执行体自己还活着、主动决定重试，跟"上一次执行异常终止"是两回事，
 * 用状态把这个区别显式标记出来，下一次投递会走 `claim()` 的
 * `ClaimedFresh` 分支（见 `BackupTaskService::resetForRetry()` 文档）。
 * 其余错误（备份内容生成失败等数据类问题）立即 `markFailed` 并删除任务，
 * 不重试。
 *
 * `runtime/` 只作流式中转：临时文件路径由 `BackupExecutionService`
 * 管理，该服务内部用 `finally` 保证任务成功/失败两条路径都不遗留文件；
 * 本类不直接接触临时文件路径。
 */
final class BackupJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly BackupTaskService $taskService,
        private readonly BackupExecutionService $execution,
    ) {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        $claim = $this->taskService->claim($taskId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            Log::record("db.backup task_id={$taskId} 检测到上一次执行异常终止（worker 被杀/重启），安全重来一遍", 'warning');
            $this->taskService->restartAfterCrash($taskId);
        }

        try {
            $result = $this->execution->produce($taskId);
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
                Log::record("db.backup task_id={$taskId} 对象存储抖动将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $this->taskService->resetForRetry($taskId);
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            Log::record("db.backup task_id={$taskId} 失败：" . $e->getMessage(), 'warning');
            $this->taskService->markFailed($taskId, $e->getMessage());
            $job->delete();
        }
    }
}
