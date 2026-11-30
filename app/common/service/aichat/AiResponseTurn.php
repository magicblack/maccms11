<?php

declare(strict_types=1);

namespace app\common\service\aichat;

/**
 * `AiResponsesService::prepare()` 的结果：本轮的归属、请求、响应 id、所在会话与已扣的会员额度流水。
 *
 * 客户端动作回传后的续接另带 `$resume`：暂停时的消息快照、循环状态、
 * 已用的模型调用次数，以及要交给模型的那条工具结果。续接不扣会员额度（`ledgerId` 为 0），结果写成会话里的一条助手消息。
 */
final class AiResponseTurn
{
    /**
     * @param array{action_row_id: int, previous_response_id: string, history: list<array{role: string, content: string, tool_calls?: array<int, array{id: string, name: string, arguments: string}>, tool_call_id?: string}>, state: array<string, mixed>, calls: int, tool_call_id: string, tool_result: string}|null $resume
     */
    public function __construct(
        public readonly AiThreadOwner $owner,
        public readonly AiResponsesRequest $request,
        public readonly string $responseId,
        public readonly int $threadId,
        public readonly string $threadUid,
        public readonly bool $isNewThread,
        public readonly int $ledgerId,
        public readonly ?array $resume = null,
    ) {
    }
}
