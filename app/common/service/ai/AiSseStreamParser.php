<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * OpenAI 兼容 `chat/completions` 流式响应（`stream: true`，SSE）的增量解析器。
 *
 * 按行解析：`data: {...}` 是一个 chunk，`data: [DONE]` 是结束标记；空行、`:` 开头的注释（保活）、`event:`/`id:`/`retry:`
 * 字段与解不出 JSON 的 `data:` 行一律跳过。一行可以被拆在多次 `feed()` 里，解析器自己缓冲到换行。
 *
 * 工具调用按 `index` 拼接：首片带 `id`/`function.name`，之后每片只带 `function.arguments` 的增量。收到结束原因
 * （`finish_reason`）或 `[DONE]` 时按 index 顺序逐个发 `tool_call_done`。
 *
 * 正常结束 = 收到 `[DONE]`，或流结束（`finish()`）时已收到结束原因（部分兼容端点不发 `[DONE]`）；两者都没有就是中途
 * 中断，`finish()` 抛 `AiStreamInterruptedException`，带已收到的部分结果。
 */
final class AiSseStreamParser
{
    /** @var callable(AiStreamEvent): void */
    private $onEvent;

    private string $buffer = '';

    private string $text = '';

    /** @var array<int, array{id: string, name: string, arguments: string}> */
    private array $tools = [];

    private bool $toolsFlushed = false;

    private ?string $finishReason = null;

    private int $outputTokens = 0;

    private bool $done = false;

    private bool $received = false;

    /** @param callable(AiStreamEvent): void $onEvent */
    public function __construct(callable $onEvent)
    {
        $this->onEvent = $onEvent;
    }

    /** @throws AiResponseInvalidException 上游在流里返回错误对象 */
    public function feed(string $chunk): void
    {
        if ($this->done) {
            return;
        }
        $this->buffer .= $chunk;
        while (!$this->done && ($pos = strpos($this->buffer, "\n")) !== false) {
            $line         = rtrim(substr($this->buffer, 0, $pos), "\r");
            $this->buffer = substr($this->buffer, $pos + 1);
            $this->line($line);
        }
    }

    /**
     * 上游关闭连接：处理没有换行的最后一行，判断是否正常结束。
     *
     * @throws AiStreamInterruptedException
     * @throws AiResponseInvalidException
     */
    public function finish(): void
    {
        if (!$this->done && $this->buffer !== '') {
            $line         = rtrim($this->buffer, "\r");
            $this->buffer = '';
            $this->line($line);
        }
        if ($this->done) {
            return;
        }
        if ($this->finishReason === null) {
            throw new AiStreamInterruptedException($this->result());
        }
        $this->complete();
    }

    /** 是否已经产出过事件（用于区分「一开始就失败」与「中途中断」）。 */
    public function receivedAny(): bool
    {
        return $this->received;
    }

    public function result(): AiCompletionResult
    {
        $calls = [];
        ksort($this->tools);
        foreach ($this->tools as $tool) {
            $calls[] = new AiToolCall($tool['id'], $tool['name'], $tool['arguments']);
        }

        return new AiCompletionResult($this->text, $this->outputTokens, $calls, $this->finishReason);
    }

    private function line(string $line): void
    {
        if (!str_starts_with($line, 'data:')) {
            return;
        }
        $data = trim(substr($line, 5));
        if ($data === '[DONE]') {
            $this->flushTools();
            $this->complete();

            return;
        }
        $json = json_decode($data, true);
        if (!is_array($json)) {
            return;
        }
        if (isset($json['error'])) {
            throw new AiResponseInvalidException('AI 流式响应返回错误');
        }

        $choice = is_array($json['choices'][0] ?? null) ? $json['choices'][0] : [];
        $delta  = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];

        $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;
        if (is_string($reasoning) && $reasoning !== '') {
            $this->emit(AiStreamEvent::reasoning($reasoning));
        }
        if (is_string($delta['content'] ?? null) && $delta['content'] !== '') {
            $this->text .= $delta['content'];
            $this->emit(AiStreamEvent::text($delta['content']));
        }
        if (is_array($delta['tool_calls'] ?? null) && !$this->toolsFlushed) {
            foreach ($delta['tool_calls'] as $part) {
                if (is_array($part)) {
                    $this->toolPart($part);
                }
            }
        }
        if (is_string($choice['finish_reason'] ?? null) && $choice['finish_reason'] !== '') {
            $this->finishReason = $choice['finish_reason'];
            $this->flushTools();
        }

        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : null;
        if ($usage !== null && (isset($usage['completion_tokens']) || isset($usage['output_tokens']))) {
            $this->outputTokens = (int) ($usage['completion_tokens'] ?? $usage['output_tokens']);
            $this->emit(AiStreamEvent::usage($this->outputTokens));
        }
    }

    /** @param array<mixed> $part */
    private function toolPart(array $part): void
    {
        $index    = (int) ($part['index'] ?? 0);
        $function = is_array($part['function'] ?? null) ? $part['function'] : [];
        $id       = is_string($part['id'] ?? null) ? $part['id'] : '';
        $name     = is_string($function['name'] ?? null) ? $function['name'] : '';
        $args     = is_string($function['arguments'] ?? null) ? $function['arguments'] : '';

        $tool = $this->tools[$index] ?? ['id' => '', 'name' => '', 'arguments' => ''];
        if ($id !== '') {
            $tool['id'] = $id;
        }
        if ($name !== '') {
            $tool['name'] = $name;
        }
        $tool['arguments'] .= $args;
        $this->tools[$index] = $tool;

        $this->emit(AiStreamEvent::toolCallDelta($index, new AiToolCall($id, $name, $args)));
    }

    private function flushTools(): void
    {
        if ($this->toolsFlushed) {
            return;
        }
        $this->toolsFlushed = true;
        ksort($this->tools);
        foreach ($this->tools as $index => $tool) {
            $this->emit(AiStreamEvent::toolCallDone($index, new AiToolCall($tool['id'], $tool['name'], $tool['arguments'])));
        }
    }

    private function complete(): void
    {
        $this->done = true;
        $this->emit(AiStreamEvent::done($this->finishReason));
    }

    private function emit(AiStreamEvent $event): void
    {
        $this->received = true;
        ($this->onEvent)($event);
    }
}
