<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * `AiDriverInterface::complete()` 的返回值（阶段 16「AI 与数据分析」计划
 * 任务包 16C）：`outputTokens` 是驱动从响应里解出的真实输出 token 数
 * （解不出时驱动应回退为 0，不做估算——`AiBudgetGuard::costForOutputTokens()`
 * 按这个值计费，宁可少计费也不凭空估一个可能偏高的数字）。
 *
 * ：`toolCalls` 是模型发起的工具调用（请求带了 `tools` 才会有；此时 `text` 可以为空串），
 * `finishReason` 是服务商给的结束原因（`stop`/`length`/`tool_calls`…，没给为 null）。流式调用的汇总结果也是本类。
 */
final class AiCompletionResult
{
    public function __construct(
        public readonly string $text,
        public readonly int $outputTokens,
        /** @var list<AiToolCall> */
        public readonly array $toolCalls = [],
        public readonly ?string $finishReason = null,
    ) {
    }
}
