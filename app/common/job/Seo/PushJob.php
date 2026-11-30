<?php

declare(strict_types=1);

namespace app\common\job\Seo;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\seo\SeoPushResponseInvalidException;
use app\common\service\seo\SeoPushService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * SEO 推送队列任务（队列 `seo.push`，阶段 13「系统设置与外部整合」计划
 * 任务包 13E，v11 取舍 9）：`SeoPushService::register()` 只负责配额检查、
 * 落库、入队，真正调用目标端点在这里（经 `SeoPushService::deliver()`）。
 * 结构与重试分类严格照抄 `app\common\job\Sms\SendJob`/
 * `app\common\job\Mail\SendJob` 的既定口径：
 *
 * - `NetworkErrorKind::Timeout`/`ServerError`/`ConnectionFailed` 且尝试
 *   次数未达上限（3 次）时 `release()` 延迟重试（`30 * attempts` 秒退避）。
 * - `NetworkErrorKind::ClientError`、`BlockedUrlException`（SSRF 拦截）、
 *   `SeoPushResponseInvalidException`（响应不可解析或表达业务失败），
 *   以及可重试错误耗尽重试次数，一律立即 `markFailed()` + `delete()`。
 *
 * `fire()` 顶层 `catch (Throwable)` 兜底（8B 遗留 P2 教训：任何未预料
 * 异常也必须让任务干净退出，不能让 think-queue 的 worker 因未捕获异常
 * 反复原样重投）。
 *
 * **安全重投**：推送任务没有 `running` 中间态（见 `seo_push_task` 迁移
 * 文档），`process()` 一开始按 `status===queued` 判断是否已经处理完，
 * think-queue at-least-once 语义下同一任务被重复投递时天然幂等跳过
 * （同 `app\common\job\Sms\SendJob` 对 `msg.status` 的既定判断）。
 *
 * @phpstan-type PushJobData array{task_id: int}
 */
final class PushJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(private readonly SeoPushService $seoPushService)
    {
    }

    /**
     * @param PushJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->process($job, $data);
        } catch (Throwable $e) {
            Log::record('seo.push task_id=' . $data['task_id'] . ' 未预期异常：' . $this->seoPushService->redactDiagnostic($e->getMessage()), 'error');
            $job->delete();
        }
    }

    /**
     * @param PushJobData $data
     */
    private function process(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        $row = $this->seoPushService->findRaw($taskId);
        if ($row === null || (int) $row['status'] !== SeoPushService::STATUS_QUEUED) {
            // 不存在（被清理）或已经处理完（重复投递）——直接结束，不重复推送。
            $job->delete();

            return;
        }

        try {
            $this->seoPushService->deliver($taskId, (string) $row['endpoint'], (string) $row['url']);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("seo.push task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $this->seoPushService->redactDiagnostic($e->getMessage()), 'warning');
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            $this->seoPushService->markFailed($taskId, $e->kind->value, $e->getMessage());
            $job->delete();

            return;
        } catch (BlockedUrlException $e) {
            $this->seoPushService->markFailed($taskId, 'blocked', $e->getMessage());
            $job->delete();

            return;
        } catch (SeoPushResponseInvalidException $e) {
            $this->seoPushService->markFailed($taskId, $e->reason, $e->getMessage());
            $job->delete();

            return;
        }

        $job->delete();
    }
}
