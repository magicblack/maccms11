<?php

declare(strict_types=1);

namespace app\common\job\Ai;

use app\common\service\ai\AiDriverInterface;
use app\common\service\ai\AiJobService;
use app\common\service\ai\AiResponseInvalidException;
use app\common\service\ai\AiTestEnvironmentBlockedException;
use app\common\service\ai\ThemeAiPostProcessException;
use app\common\service\ai\ThemeAiService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 主题 AI 任务：队列 `ai.task` 上与
 * {@see TaskJob} 并列的第二个 job 类——主题任务（`task_kind=theme_a`）在
 * 模型调用完成后还有**后处理**（解析输出 → 消毒 → 创建/更新主题或归一
 * 检测结果），不能由 TaskJob 先行消费并把任务推进到 done，所以由
 * `ThemeAiService` 入队时指定本类（`Queue::push(ThemeAiJob::class, ...)`
 * ——同一条队列可以承载多个 job 类，worker 配置不变）。
 *
 * 流程与状态机语义照 {@see TaskJob}（重试分类、顶层兜底、幂等认领），
 * 差异只有一处：**模型调用成功后不立即 markDone**——先做后处理，后处理
 * 失败（{@see ThemeAiPostProcessException}，逐条错误）时任务落 `failed`
 * 且 `error` 带逐条原因（issue 验收 4：不能只给「生成失败」）；后处理
 * 成功才 markDone 并把结构化结果写进 `ai_task.result`（幂等条件更新，
 * 迟到的重复投递写不进终态行）。
 *
 * @phpstan-type TaskJobData array{task_id: int}
 */
final class ThemeAiJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly AiJobService $aiJobService,
        private readonly AiDriverInterface $driver,
        private readonly ThemeAiService $themeAiService,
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
            Log::record("ai.task theme task_id={$taskId} 未预期异常：" . $e->getMessage(), 'error');

            try {
                $this->aiJobService->markFailed($taskId, 'internal_error');
            } catch (Throwable) {
                // 兜底路径本身也不能再抛出——同 TaskJob::fire() 的既定口径。
            }

            $job->delete();
        }

        $this->purgeImageDataIfTerminal($taskId);
    }

    /**
     * detect 的截图 base64（可达 8MB）只在任务执行期间有用：任务到达终态后把它从
     * `ai_task.params` 里清掉（审核 P2-14：全仓没有 ai_task 清理，按限流 50 次/小时/管理员
     * 算，不清会让库按每小时数百 MB 增长）。重试期间（仍是 processing）不动——重试要用它。
     * 清理失败只记日志，不影响任务结果。
     */
    private function purgeImageDataIfTerminal(int $taskId): void
    {
        try {
            $task = $this->aiJobService->findRaw($taskId);
            if ($task === null || (int) $task['status'] < AiJobService::STATUS_DONE) {
                return;
            }
            $params = $this->decodeParams($task);
            if (!array_key_exists('image_data', $params)) {
                return;
            }
            unset($params['image_data']);
            $params['image_data_purged'] = true;
            Db::name('ai_task')->where('id', $taskId)->update([
                'params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (Throwable $e) {
            Log::record("ai.task theme task_id={$taskId} 清理截图数据失败：" . $e->getMessage(), 'warning');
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
                // 已被并发的另一次投递抢先处理，跳过（8B 幂等范式）。
                return;
            }
        } elseif ($status !== AiJobService::STATUS_PROCESSING) {
            // 已是终态（done/failed），不重复处理。
            return;
        }

        // 按日花费上限（停止式）：与 deliver() 同口径。
        $scope = (string) ($task['scope'] ?? 'ai');
        if (!$this->aiJobService->budgetRemaining($scope)) {
            $this->aiJobService->markFailed($taskId, 'daily_spend_limit_reached');
            $job->delete();

            return;
        }

        // 任务入队后站长可能已关闭主题 AI：关闭后不得再出站（v10 `themeAiChat:1006` 闸门）。
        if (!$this->themeAiService->isThemeAiEnabled()) {
            $this->aiJobService->markFailed($taskId, 'theme_ai_disabled');
            $job->delete();

            return;
        }

        // detect 的 URL 模式在任务内抓取证据并组装完整 user 提示；页面 title 留给后处理补主题名（v10 `detect:1635`）。
        $params  = $this->decodeParams($task);
        $prompt  = (string) $task['prompt'];
        $images  = [];
        $suggest = '';
        if ((string) ($task['task_kind'] ?? '') === 'theme_a' && ($params['action'] ?? '') === 'detect') {
            try {
                $built   = $this->themeAiService->buildDetectUserPrompt($params);
                $prompt  = $built['prompt'];
                $images  = $built['images'];
                $suggest = $built['title'];
            } catch (ThemeAiPostProcessException $e) {
                $this->aiJobService->markFailed($taskId, 'theme_post_process: ' . implode('; ', $e->errors));
                $job->delete();

                return;
            }
        }

        $cfg     = $this->aiJobService->scopeConfigFor((string) ($task['scope'] ?? 'ai'));
        $request = $this->aiJobService->buildRequest($task, $cfg)->withPromptAndImages($prompt, $images);

        try {
            $result = $this->driver->complete($request);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("ai.task theme task_id={$taskId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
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

        // 模型调用已成功（已出站、已计费）：先把花费记账，再做后处理。后处理失败时任务 failed，
        // 逐条错误写 error，同时模型原文与 token/花费列照常落库（审核 P2-4：事后可排障、
        // 日花费上限不被低估）。
        $costCents = $this->aiJobService->costFor($result->outputTokens, $scope);
        $this->aiJobService->recordSpend($costCents, $scope);

        try {
            $resultArr = $this->themeAiService->postProcess(array_merge($task, ['output' => $result->text, 'suggest_name' => $suggest]));
        } catch (ThemeAiPostProcessException $e) {
            $this->aiJobService->markFailed($taskId, 'theme_post_process: ' . implode('; ', $e->errors), $result->text, $result->outputTokens, $costCents);
            $job->delete();

            return;
        }

        try {
            $resultJson = json_encode($resultArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            Log::record("ai.task theme task_id={$taskId} 结果序列化失败：" . $e->getMessage(), 'error');
            $this->aiJobService->markFailed($taskId, 'theme_post_process: result_encode_failed', $result->text, $result->outputTokens, $costCents);
            $job->delete();

            return;
        }

        // status=done 与 result 同一条 UPDATE（审核 P2-7）：轮询方读到 done 时 result 必已就位。
        $this->aiJobService->markDone($taskId, $result->text, $result->outputTokens, $costCents, $resultJson);
        $job->delete();
    }

    /**
     * @param array<string, mixed> $task
     *
     * @return array<string, mixed>
     */
    private function decodeParams(array $task): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode((string) ($task['params'] ?? ''), true);

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }
}
