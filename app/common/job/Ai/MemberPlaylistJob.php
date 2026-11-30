<?php

declare(strict_types=1);

namespace app\common\job\Ai;

use app\common\service\ai\AiCapabilityUnsupportedException;
use app\common\service\ai\AiJobService;
use app\common\service\ai\AiResponseInvalidException;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\ai\MemberPlaylistException;
use app\common\service\ai\MemberPlaylistService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * AI 片单生成的队列任务：队列 `ai.task`。认领、租约、重试口径照 {@see MemberAiImageJob}；
 * 任务进入终态失败时退还会员额度。已被取消（`ai_task` 不再是 queued/processing）的任务直接丢弃，不调用模型。
 * 花费按 0 记（站点级只计调用次数，入队时已计）。
 *
 * @phpstan-type TaskJobData array{task_id: int}
 */
final class MemberPlaylistJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly MemberPlaylistService $playlistService,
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

            return;
        } catch (Throwable $e) {
            $broken = self::isBrokenConnection($e);

            // ：worker 空闲超过 MySQL wait_timeout 后连接被服务端关闭，首条任务
            // 第一个查询抛 2006/2013。关闭失效连接重试一次，而不是直接吞掉异常删 job。
            if ($broken) {
                Log::record("ai.task member_playlist task_id={$taskId} 数据库连接失效，关闭并重试一次：" . $e->getMessage(), 'warning');
                Db::connect()->close();

                try {
                    $this->process($job, $taskId);

                    return;
                } catch (Throwable $retryError) {
                    $e      = $retryError;
                    $broken = self::isBrokenConnection($retryError);
                }
            }

            Log::record("ai.task member_playlist task_id={$taskId} 未预期异常：" . $e->getMessage(), 'error');

            try {
                $this->fail($taskId, 'internal_error');
                $terminalWritten = true;
            } catch (Throwable) {
                // 兜底路径本身也不能再抛出——同 TaskJob::fire() 的既定口径。
                $terminalWritten = false;
            }

            if (!$terminalWritten && $broken) {
                // 重连后仍断连（DB 整体不可用）、终态也写不进去：不删除 job，放回队列稍后重投，
                // 避免「job 被删、ai_task 永久 queued」。
                Log::record("ai.task member_playlist task_id={$taskId} 数据库仍不可用，稍后重投：" . $e->getMessage(), 'error');
                $job->release(self::RETRY_DELAY_SECONDS);

                return;
            }

            $job->delete();
        }
    }

    /** 识别「MySQL 服务端关闭了空闲连接」一类断连错误（SQLSTATE 2006/2013）。 */
    private static function isBrokenConnection(Throwable $e): bool
    {
        $message = $e->getMessage();

        foreach (['server has gone away', 'lost connection', 'no connection to the server'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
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
                // 并发的另一次投递抢先认领（或刚被取消），丢弃这一份。
                $job->delete();

                return;
            }
        } elseif ($status === AiJobService::STATUS_PROCESSING) {
            if (!$this->playlistService->mayResume($task)) {
                $job->delete();

                return;
            }
        } else {
            // 已是终态（done/failed，含已取消），不重复处理。
            $job->delete();

            return;
        }

        if (!$this->aiJobService->budgetRemaining((string) ($task['scope'] ?? 'ai'))) {
            $this->fail($taskId, 'daily_spend_limit_reached');
            $job->delete();

            return;
        }

        try {
            $result = $this->playlistService->generate($task);
        } catch (MemberPlaylistException $e) {
            $this->fail($taskId, 'member_playlist_failed: ' . $e->reason);
            $job->delete();

            return;
        } catch (NetworkException $e) {
            $this->handleNetworkError($job, $taskId, $e);

            return;
        } catch (AiResponseInvalidException|AiCapabilityUnsupportedException|BlockedUrlException|AiTestEnvironmentBlockedException $e) {
            $this->fail($taskId, 'member_playlist_failed: ' . $e->getMessage());
            $job->delete();

            return;
        }

        if ($result !== null) {
            $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->aiJobService->markDone($taskId, $json, 0, 0, $json);
        }
        $job->delete();
    }

    private function handleNetworkError(Job $job, int $taskId, NetworkException $e): void
    {
        $retryable = in_array($e->kind, [NetworkErrorKind::ServerError, NetworkErrorKind::ConnectionFailed], true);

        if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
            Log::record("ai.task member_playlist task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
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
        $this->playlistService->refund($taskId);
    }
}
