<?php

declare(strict_types=1);

namespace app\common\job\Content;

use app\common\service\contentbatch\ContentBatchTaskService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 内容按筛选批量（队列 `content.batch`，）：每次投递执行一片（{@see ContentBatchTaskService::SLICE_CHUNKS} 块），
 * 没处理完就重新投递自己；任何异常把任务标记失败、不重试（批量写不做盲目重跑，原因见 ContentBatchTaskService 类文档）。
 */
final class BatchJob
{
    public function __construct(
        private readonly ContentBatchTaskService $taskService,
    ) {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];
        try {
            if (!$this->taskService->runSlice($taskId)) {
                $this->taskService->requeue($taskId);
            }
        } catch (Throwable $e) {
            Log::record("content.batch task_id={$taskId} 失败：" . $e->getMessage(), 'warning');
            $this->taskService->markFailed($taskId, $e->getMessage());
        }
        $job->delete();
    }
}
