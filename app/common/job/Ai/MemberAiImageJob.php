<?php

declare(strict_types=1);

namespace app\common\job\Ai;

use app\common\service\ai\AiJobService;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\ai\MemberAiImageService;
use app\common\service\ai\ThemeAiImageException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 会员 AI 文生图的队列任务：队列 `ai.task`。认领、租约、幂等、重试口径照
 * {@see ThemeAiImageJob}；差异只有一处——**任务进入终态失败时退还会员额度**（`MemberAiImageService::refund()`，按流水条件更新，
 * 重复投递只退一次）。花费按 0 记（站点级只计调用次数，入队时已计）。
 *
 * @phpstan-type TaskJobData array{task_id: int}
 */
final class MemberAiImageJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly MemberAiImageService $imageService,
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
            Log::record("ai.task member_image task_id={$taskId} 未预期异常：" . $e->getMessage(), 'error');

            try {
                $this->fail($taskId, 'internal_error');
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

        $scope = (string) ($task['scope'] ?? 'ai');

        // 按日花费上限（停止式）：与 deliver()/ThemeAiJob 同口径。
        if (!$this->aiJobService->budgetRemaining($scope)) {
            $this->fail($taskId, 'daily_spend_limit_reached');
            $job->delete();

            return;
        }

        // 幂等：上一次已经落地（崩在 markDone 之前），不再出图。
        $result = $this->imageService->storedResult($task);
        if ($result === null) {
            try {
                $result = $this->imageService->execute($task);
            } catch (ThemeAiImageException $e) {
                $this->fail($taskId, 'member_image_failed: ' . $e->reason);
                $job->delete();

                return;
            } catch (NetworkException $e) {
                $this->handleNetworkError($job, $taskId, $e);

                return;
            } catch (BlockedUrlException|AiTestEnvironmentBlockedException $e) {
                $this->fail($taskId, $e->getMessage());
                $job->delete();

                return;
            }

            $this->imageService->persistResult($taskId, $result);
        }

        $this->aiJobService->markDone($taskId, (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 0);
        $job->delete();
    }

    private function handleNetworkError(Job $job, int $taskId, NetworkException $e): void
    {
        $retryable = in_array($e->kind, [NetworkErrorKind::ServerError, NetworkErrorKind::ConnectionFailed], true);

        if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
            Log::record("ai.task member_image task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
            $this->aiJobService->recordTransientError($taskId, $e->kind->value . ': ' . $e->getMessage());
            $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

            return;
        }

        $this->fail($taskId, $e->kind->value . ': ' . $e->getMessage());
        $job->delete();
    }

    /** 终态失败：标记任务失败并退还会员额度。 */
    private function fail(int $taskId, string $reason): void
    {
        $this->aiJobService->markFailed($taskId, $reason);
        $this->imageService->refund($taskId);
    }
}
