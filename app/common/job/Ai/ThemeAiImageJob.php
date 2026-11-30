<?php

declare(strict_types=1);

namespace app\common\job\Ai;

use app\common\service\ai\AiJobService;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\ai\ThemeAiImageException;
use app\common\service\ai\ThemeAiImageService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * AI 生成 Logo/头像的队列任务：队列 `ai.task` 上与 {@see TaskJob}、
 * {@see ThemeAiJob} 并列的 job 类。状态机、顶层兜底口径照 {@see ThemeAiJob}，差异：
 *
 * - **认领**：`queued→processing` 条件更新只有一个赢家；已在 `processing` 的重复投递只在
 *   「已记录过瞬时错误」或「租约过期」时才接着做（{@see ThemeAiImageService::mayResume()}），
 *   否则视为并发重复投递，直接丢弃——不会为同一个任务调两次图片接口；
 * - **幂等**：落地后先把 `{kind,annex_id,url}` 写进 `ai_task.result`，再 `markDone`；重投递
 *   看到已有结果就只补 `markDone`，不再出图；花费只在 `markDone` 真正推进到 done 时记一次
 *   （`image_cost_cents` 分；0 时 `AiBudgetGuard::recordSpend` 本身不累加）；
 * - **重试**：只重试连接失败与 5xx（最多 3 次）。**超时不重试**——服务商可能已出图并计费，
 *   重试会重复计费，站长可以手动再点一次（受每管理员限流约束）。
 *
 * @phpstan-type TaskJobData array{task_id: int}
 */
final class ThemeAiImageJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly ThemeAiImageService $imageService,
    ) {
    }

    /**
     * @param TaskJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        try {
            $this->process($job, $taskId);
        } catch (Throwable $e) {
            Log::record("ai.task theme_image task_id={$taskId} 未预期异常：" . $e->getMessage(), 'error');

            try {
                $this->aiJobService->markFailed($taskId, 'internal_error');
            } catch (Throwable) {
                // 兜底路径本身也不能再抛出——同 TaskJob::fire() 的既定口径。
            }

            $job->delete();
        }
    }

    private function process(Job $job, int $taskId): void
    {
        $task = $this->aiJobService->findRaw($taskId);
        if ($task === null) {
            $job->delete();

            return;
        }

        $status = (int) $task['status'];
        if ($status === AiJobService::STATUS_QUEUED) {
            if (!$this->aiJobService->markProcessing($taskId)) {
                // 并发的另一次投递抢先认领，丢弃这一份。
                $job->delete();

                return;
            }
        } elseif ($status === AiJobService::STATUS_PROCESSING) {
            if (!$this->imageService->mayResume($task)) {
                // 另一份投递正在处理（租约未过期、也不是重试），丢弃这一份。
                $job->delete();

                return;
            }
        } else {
            // 已是终态（done/failed），不重复处理。
            $job->delete();

            return;
        }

        $scope = (string) ($task['scope'] ?? 'theme_ai');

        // 按日花费上限（停止式）：与 deliver()/ThemeAiJob 同口径。
        if (!$this->aiJobService->budgetRemaining($scope)) {
            $this->aiJobService->markFailed($taskId, 'daily_spend_limit_reached');
            $job->delete();

            return;
        }

        // 幂等：上一次已经落地（崩在 markDone 之前），不再出图。
        $result = $this->imageService->storedResult($task);
        if ($result === null) {
            try {
                $result = $this->imageService->execute($task);
            } catch (ThemeAiImageException $e) {
                $this->aiJobService->markFailed($taskId, 'theme_image_failed: ' . $e->reason);
                $job->delete();

                return;
            } catch (NetworkException $e) {
                $this->handleNetworkError($job, $taskId, $e);

                return;
            } catch (BlockedUrlException|AiTestEnvironmentBlockedException $e) {
                $this->aiJobService->markFailed($taskId, $e->getMessage());
                $job->delete();

                return;
            }

            $this->imageService->persistResult($taskId, $result);
        }

        $costCents = $this->imageService->imageCostCents();
        $output    = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->aiJobService->markDone($taskId, $output, 0, $costCents)) {
            $this->aiJobService->recordSpend($costCents, $scope);
        }
        $job->delete();
    }

    private function handleNetworkError(Job $job, int $taskId, NetworkException $e): void
    {
        $retryable = in_array($e->kind, [NetworkErrorKind::ServerError, NetworkErrorKind::ConnectionFailed], true);

        if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
            Log::record("ai.task theme_image task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
            $this->aiJobService->recordTransientError($taskId, $e->kind->value . ': ' . $e->getMessage());
            $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

            return;
        }

        $this->aiJobService->markFailed($taskId, $e->kind->value . ': ' . $e->getMessage());
        $job->delete();
    }
}
