<?php

declare(strict_types=1);

namespace app\common\job\Annex;

use app\common\service\database\ClaimOutcome;
use app\common\service\upload\AnnexToolService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 附件台账「扫存储」工具的预览 + 执行（队列 `annex.scan`，阶段 18T
 * 「图片本地化与附件台账工具」计划 §2）：`POST /admin/annexes/scan`
 * 登记的预览任务、`POST /admin/annexes/scan/execute` 登记的执行任务都
 * 投到这一个队列，`payload.phase` 区分具体是哪一段。写法与
 * {@see \app\common\job\Annex\VerifyJob} 完全同构，崩溃恢复语义同样是
 * 「预览安全重来一遍、执行绝不自动重跑」，见该类文档。
 */
final class ScanJob
{
    public function __construct(
        private readonly AnnexToolService $service,
    ) {
    }

    /**
     * @param array{phase: string, task_id?: int, execution_id?: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        if ($data['phase'] === 'execute') {
            $this->fireExecute($job, (int) ($data['execution_id'] ?? 0));

            return;
        }

        $this->firePreview($job, (int) ($data['task_id'] ?? 0));
    }

    private function firePreview(Job $job, int $taskId): void
    {
        $claim = $this->service->claimPreview($taskId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            Log::record("annex.scan task_id={$taskId} 预览检测到上一次执行异常终止，安全重来一遍", 'warning');
            $this->service->restartPreviewAfterCrash($taskId);
        }

        try {
            $result = $this->service->runPreview(AnnexToolService::TYPE_SCAN);
            $this->service->completePreview($taskId, $result['rows'], $result['truncated']);
            $job->delete();
        } catch (Throwable $e) {
            Log::record("annex.scan task_id={$taskId} 预览失败：" . $e->getMessage(), 'error');
            $this->service->markPreviewFailed($taskId, $e->getMessage());
            $job->delete();
        }
    }

    private function fireExecute(Job $job, int $executionId): void
    {
        $claim = $this->service->claimExecution($executionId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            $message = '上一次执行异常终止（worker 被杀/重启），为避免对候选集合做出不一致的判断，本次不自动重试；请人工确认后重新发起一次预览并执行';
            Log::record("annex.scan execution_id={$executionId} {$message}", 'warning');
            $this->service->markExecutionFailed($executionId, $message);
            $job->delete();

            return;
        }

        try {
            $result = $this->service->execute($executionId);
            $this->service->markExecutionDone($executionId, $result);
            $job->delete();
        } catch (Throwable $e) {
            Log::record("annex.scan execution_id={$executionId} 执行失败：" . $e->getMessage(), 'warning');
            $this->service->markExecutionFailed($executionId, $e->getMessage());
            $job->delete();
        }
    }
}
