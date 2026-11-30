<?php

declare(strict_types=1);

namespace app\common\job\Content;

use app\common\service\playfail\PlayFailBatchService;
use think\queue\Job;

/**
 * 播放失败按筛选批量处置（队列 `playfail.batch`，）：单个任务在
 * 一次 job 内完成（分阶段见 {@see PlayFailBatchService::run()}）；异常已由
 * run() 内部兜住并标记 failed，这里不再重试。
 */
final class PlayFailBatchJob
{
    public function __construct(private readonly PlayFailBatchService $batchService)
    {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $this->batchService->run((int) $data['task_id']);
        $job->delete();
    }
}
