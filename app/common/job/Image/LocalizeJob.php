<?php

declare(strict_types=1);

namespace app\common\job\Image;

use app\common\service\database\ClaimOutcome;
use app\common\service\image\ImageLocalizeService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 图片本地化异步执行（队列 `image.localize`，阶段 18T「图片本地化与
 * 附件台账工具」计划 §1.2）：`POST /admin/images/localize` 登记的任务
 * 在这里真正分批执行。
 *
 * **崩溃恢复：安全重来一遍**（同 18K-A `Integrity\ScanJob`，不同 18K-B
 * `Malware\CleanJob`）：每一步写回都是条件更新、失败/成功记录都是幂等
 * upsert/delete，重跑不会产生数据损坏，见
 * `ImageLocalizeService` 类文档「崩溃恢复语义」。
 */
final class LocalizeJob
{
    public function __construct(
        private readonly ImageLocalizeService $service,
    ) {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        $claim = $this->service->claim($taskId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            Log::record("image.localize task_id={$taskId} 检测到上一次执行异常终止（worker 被杀/重启），安全重来一遍", 'warning');
            $this->service->restartAfterCrash($taskId);
        }

        try {
            $this->service->execute($taskId);
            $this->service->markDone($taskId);
            $job->delete();
        } catch (Throwable $e) {
            Log::record("image.localize task_id={$taskId} 执行失败：" . $e->getMessage(), 'error');
            $this->service->markFailed($taskId, $e->getMessage());
            $job->delete();
        }
    }
}
