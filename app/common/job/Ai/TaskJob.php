<?php

declare(strict_types=1);

namespace app\common\job\Ai;

use app\common\service\ai\AiJobService;
use app\common\service\ai\AiResponseInvalidException;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\AiSuggestionService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * AI 调用队列任务（队列 `ai.task`，阶段 16「AI 与数据分析」计划任务包
 * 16C，v11 取舍 2）：`AiJobService::enqueue()` 只负责校验、按日调用次数
 * 配额、写 `ai_task` 台账、入队，真正调用 `AiDriverInterface::complete()`
 * 在这里（经 `AiJobService::deliver()`）。
 *
 * 重试分类严格照 8B `FetchJob`/10B `SendJob` 口径：`NetworkErrorKind` 的
 * Timeout/ServerError/ConnectionFailed 且尝试次数未达上限（3 次）时
 * `release()` 延迟重试（`30 * attempts` 秒退避）；ClientError、
 * `BlockedUrlException`（SSRF 校验命中）、`AiResponseInvalidException`
 * （响应格式不可用）、`AiTestEnvironmentBlockedException`（测试环境护栏），
 * 以及可重试错误耗尽重试次数，一律标记失败并删除任务。
 *
 * `fire()` 顶层 `catch (Throwable)` 兜底：任何未预料异常也必须让任务
 * 干净退出，不能让 think-queue 的 worker 因未捕获异常反复原样重投
 * （8B 遗留 P2 教训）；本类在此基础上额外尝试把任务标记为失败（尽力
 * 而为，标记本身失败也不再向上抛出）——AI 任务比一般通知类任务更值得
 * 保留一个可追溯的终态，不满足于"只是不让 worker 崩"。
 *
 * ：调用成功后立即同步引用这个任务的 AI 建议（`AiSuggestionService::syncTask()`），
 * `config.ai_content.auto_adopt_empty` 照 v10 在生成完成时就采纳空字段，不等后台打开列表才惰性回填。
 * 同步失败只记日志，不改变任务终态（建议在列表/采纳路径上还会惰性回填一次）。
 *
 * @phpstan-type TaskJobData array{task_id: int}
 */
final class TaskJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly AiSuggestionService $aiSuggestionService,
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
            Log::record("ai.task task_id={$taskId} 未预期异常：" . $e->getMessage(), 'error');

            try {
                $this->aiJobService->markFailed($taskId, 'internal_error');
            } catch (Throwable) {
                // 兜底路径本身也不能再抛出——见类文档「fire() 顶层兜底」。
            }

            $job->delete();
        }
    }

    private function process(Job $job, int $taskId): void
    {
        try {
            $this->aiJobService->deliver($taskId);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("ai.task task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $this->aiJobService->recordTransientError($taskId, $e->kind->value . ': ' . $e->getMessage());
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            $this->aiJobService->markFailed($taskId, $e->kind->value . ': ' . $e->getMessage());
            $job->delete();

            return;
        } catch (BlockedUrlException|AiResponseInvalidException|AiTestEnvironmentBlockedException $e) {
            $this->aiJobService->markFailed($taskId, $e->getMessage());
            $job->delete();

            return;
        }

        $job->delete();

        try {
            $this->aiSuggestionService->syncTask($taskId);
        } catch (Throwable $e) {
            Log::record("ai.task task_id={$taskId} 同步 AI 建议失败：" . $e->getMessage(), 'warning');
        }
    }
}
