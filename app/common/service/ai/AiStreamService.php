<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 流式 AI 调用的预算入口：流式调用照常走 `AiBudgetGuard` 的三重上限，与非流式调用方
 * （`ContentTranslateService::translate()` 等）同一顺序——
 *
 * 1. 驱动不支持流式 → `AiCapabilityUnsupportedException`（不计次数）；
 * 2. 按日调用次数（拒绝式，INCR 后比较）→ 超限 429 `ai_daily_quota_exceeded`，上游不被调用；
 * 3. 按日花费已达上限 → 同上；
 * 4. 输出 token 钳制到 scope 的上限；
 * 5. 调用结束按用量记账；**中途中断**（`AiStreamInterruptedException`）按已收到的用量记账后原样抛出。
 *
 * 用量来自上游最后一个 chunk 的 `usage`（`stream_options.include_usage`）；中断时往往还没收到，记 0——与
 * `AiCompletionResult` 「解不出时回退为 0，不做估算」的既定口径一致，调用次数仍已计入第 2 步。
 */
final class AiStreamService
{
    public function __construct(
        private readonly AiStreamingDriverInterface $driver,
        private readonly AiBudgetGuard $budgetGuard,
    ) {
    }

    /**
     * @param string                        $scope   预算 scope（`ai`、`ai_content`…，需含 `daily_call_limit` 等键）
     * @param callable(AiStreamEvent): void $onEvent
     *
     * @throws ApiException                     ai_daily_quota_exceeded（429）/ dependency_unavailable（503）
     * @throws AiCapabilityUnsupportedException
     * @throws AiStreamInterruptedException
     */
    public function stream(string $scope, AiCompletionRequest $request, callable $onEvent): AiCompletionResult
    {
        if (!AiDriverRegistry::supportsStreaming($request->driver)) {
            throw new AiCapabilityUnsupportedException($request->driver, 'stream');
        }

        $this->budgetGuard->assertDailyCallBudget($scope);
        if (!$this->budgetGuard->hasSpendBudgetRemaining($scope)) {
            throw new ApiException(ErrorCode::AiDailyQuotaExceeded);
        }

        $request = $request->withMaxOutputTokens($this->budgetGuard->clampOutputTokens($request->maxOutputTokens, $scope));

        try {
            $result = $this->driver->stream($request, $onEvent);
        } catch (AiStreamInterruptedException $e) {
            $this->budgetGuard->recordSpend($this->budgetGuard->costForOutputTokens($e->partial->outputTokens, $scope), $scope);
            throw $e;
        }

        $this->budgetGuard->recordSpend($this->budgetGuard->costForOutputTokens($result->outputTokens, $scope), $scope);

        return $result;
    }
}
