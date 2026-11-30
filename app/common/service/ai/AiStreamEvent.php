<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * 流式调用产出的统一事件，与服务商的原始事件形状无关：
 *
 * - `text_delta`：正文增量（`text`）；
 * - `reasoning_delta`：思考增量（`text`，服务商给了才出，OpenAI 兼容端点的 `reasoning_content`/`reasoning`）；
 * - `tool_call_delta`：工具调用分片（`toolIndex`；`toolCall` 里 `id`/`name` 只在首片出现，`arguments` 是本片的增量）；
 * - `tool_call_done`：一个工具调用拼接完成（`toolIndex`、完整的 `toolCall`），在结束原因到达时按 index 顺序逐个发出；
 * - `usage`：用量（`outputTokens`）；
 * - `done`：流正常结束（`finishReason`，服务商没给时为 null），每次调用恰好一次，且是最后一个事件。
 *
 * 上游中途断开时不发 `done`，由驱动抛 `AiStreamInterruptedException`。
 */
final class AiStreamEvent
{
    public const TEXT_DELTA      = 'text_delta';
    public const REASONING_DELTA = 'reasoning_delta';
    public const TOOL_CALL_DELTA = 'tool_call_delta';
    public const TOOL_CALL_DONE  = 'tool_call_done';
    public const USAGE           = 'usage';
    public const DONE            = 'done';

    private function __construct(
        public readonly string $type,
        public readonly string $text = '',
        public readonly ?int $toolIndex = null,
        public readonly ?AiToolCall $toolCall = null,
        public readonly int $outputTokens = 0,
        public readonly ?string $finishReason = null,
    ) {
    }

    public static function text(string $text): self
    {
        return new self(self::TEXT_DELTA, text: $text);
    }

    public static function reasoning(string $text): self
    {
        return new self(self::REASONING_DELTA, text: $text);
    }

    public static function toolCallDelta(int $index, AiToolCall $fragment): self
    {
        return new self(self::TOOL_CALL_DELTA, toolIndex: $index, toolCall: $fragment);
    }

    public static function toolCallDone(int $index, AiToolCall $call): self
    {
        return new self(self::TOOL_CALL_DONE, toolIndex: $index, toolCall: $call);
    }

    public static function usage(int $outputTokens): self
    {
        return new self(self::USAGE, outputTokens: $outputTokens);
    }

    public static function done(?string $finishReason): self
    {
        return new self(self::DONE, finishReason: $finishReason);
    }

    /**
     * 只含本类型有意义的字段，便于测试手写期望序列。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return match ($this->type) {
            self::TEXT_DELTA, self::REASONING_DELTA     => ['type' => $this->type, 'text' => $this->text],
            self::TOOL_CALL_DELTA, self::TOOL_CALL_DONE => ['type' => $this->type, 'index' => $this->toolIndex, 'call' => $this->toolCall?->toArray()],
            self::USAGE                                 => ['type' => $this->type, 'output_tokens' => $this->outputTokens],
            default                                     => ['type' => $this->type, 'finish_reason' => $this->finishReason],
        };
    }
}
