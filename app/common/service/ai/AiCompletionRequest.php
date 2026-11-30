<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * 一次 AI 补全调用所需的全部参数（阶段 16「AI 与数据分析」计划任务包
 * 16C「AI 基础设施」）：`endpoint`/`secret`/`model` 来自 config scope
 * `ai`（`AiJobService`/`AiClient` 每次调用现读现取，不缓存在长生命周期
 * 对象里——站长改配置后下一次调用立即生效，不需要重启进程），
 * `maxOutputTokens` 是已经过 `AiBudgetGuard::clampOutputTokens()` 钳制
 * 后的值（v11 取舍 2「单次输出 token 上限」），`timeoutSeconds` 是
 * `config.ai.timeout_seconds`（v11 取舍 2「单次超时」），由
 * `AiDriverInterface` 实现直接喂给出站传输层的超时参数。
 *
 * 「AI 后台助手」追加三个可选字段，默认值均不改变既有调用方
 * （`AiJobService`/`AiSuggestionService`/`ContentTranslateService`）的
 * 产出：
 * - `history`：多轮历史消息（`[{role: 'user'|'assistant', content: string}]`），
 *   按 `system → history → 当前 prompt` 顺序拼进 `messages`（OpenAI 兼容与
 *   Anthropic 两种请求形状均支持）。默认空数组，等价于原先的单轮行为。
 * - `temperature`：非 null 时写入 OpenAI 兼容请求体；Anthropic 请求体不
 *   支持这个参数，本类不传。默认 null（不传该字段，与改造前行为一致）。
 * - `includeMaxTokensInPayload`：`false` 时 OpenAI 兼容请求体不带
 *   `max_tokens` 键（对应 v10 编辑器 AI 代理 OpenAI 分支"不传
 *   `max_tokens`"的既有行为）；Anthropic 请求体始终携带该字段，不受此
 *   开关影响（v10 该分支固定 `max_tokens=4096`）。默认 `true`，与改造前
 *   行为一致。
 *
 * 「流式输出与工具调用」追加，默认值同样不改变既有调用方：
 * - `tools`：可调用的函数定义 `[{name, description?, parameters?(JSON Schema)}]`，驱动按自己的请求形状包装
 *   （OpenAI 兼容：`{type: 'function', function: {...}}`）。默认空数组 = 不带 `tools` 键。
 * - `toolChoice`：`auto`/`none`/`required`，其它取值视为指定的函数名。默认 null = 不带该键。
 * - `history` 里可以出现工具调用轮次：`{role: 'assistant', content: '', tool_calls: [{id, name, arguments}]}`
 *   与 `{role: 'tool', tool_call_id, content}`（工具结果）。
 * - `idleTimeoutSeconds`：流式调用两次收到数据之间（含首字节之前）的空闲上限；整体墙钟上限仍是 `timeoutSeconds`。
 * - 工具循环的续轮：OpenAI 兼容请求里 `prompt` 为空串（且没有图片、history 非空）时不追加用户消息，history 的最后一条
 *   就是工具结果。
 *   非流式 `complete()` 不读它。
 *
 * 带 `tools` 或工具轮次而驱动不支持工具调用（`AiDriverRegistry::supportsTools()`）时，驱动在出站前抛
 * `AiCapabilityUnsupportedException`，不会把工具静默丢掉。
 */
final class AiCompletionRequest
{
    public function __construct(
        public readonly string $endpoint,
        public readonly string $secret,
        public readonly string $model,
        public readonly string $prompt,
        public readonly int $maxOutputTokens,
        public readonly float $timeoutSeconds,
        public readonly string $driver = AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE,
        public readonly ?string $systemPrompt = null,
        /** @var array<int, string> */
        public readonly array $images = [],
        /** @var array<int, array{role: string, content: string, tool_calls?: array<int, array{id: string, name: string, arguments: string}>, tool_call_id?: string}> */
        public readonly array $history = [],
        public readonly ?float $temperature = null,
        public readonly bool $includeMaxTokensInPayload = true,
        public readonly bool $jsonObject = false,
        /** @var array<int, array{name: string, description?: string, parameters?: array<string, mixed>}> */
        public readonly array $tools = [],
        public readonly ?string $toolChoice = null,
        public readonly float $idleTimeoutSeconds = self::DEFAULT_IDLE_TIMEOUT_SECONDS,
    ) {
    }

    /** 流式空闲上限缺省值（秒）：思考型模型首个增量前可能静默十几秒，取 30。 */
    public const DEFAULT_IDLE_TIMEOUT_SECONDS = 30.0;

    /** 是否带工具调用相关内容（函数定义或工具轮次）。 */
    public function usesTools(): bool
    {
        if ($this->tools !== []) {
            return true;
        }
        foreach ($this->history as $turn) {
            if ($turn['role'] === 'tool' || isset($turn['tool_calls'])) {
                return true;
            }
        }

        return false;
    }

    /** 预算钳制后的变体（`AiStreamService`）。 */
    public function withMaxOutputTokens(int $maxOutputTokens): self
    {
        return $this->copy(maxOutputTokens: $maxOutputTokens);
    }

    /**
     * 任务内组装变体（：detect 的完整 user 提示与截图在
     * `ThemeAiJob` 内组装后才出站；台账 `prompt` 列存的是入队侧摘要）。
     *
     * @param array<int, string> $images
     */
    public function withPromptAndImages(string $prompt, array $images): self
    {
        return $this->copy(prompt: $prompt, images: $images);
    }

    /** @param array<int, string>|null $images */
    private function copy(?string $prompt = null, ?array $images = null, ?int $maxOutputTokens = null): self
    {
        return new self(
            endpoint: $this->endpoint,
            secret: $this->secret,
            model: $this->model,
            prompt: $prompt                   ?? $this->prompt,
            maxOutputTokens: $maxOutputTokens ?? $this->maxOutputTokens,
            timeoutSeconds: $this->timeoutSeconds,
            driver: $this->driver,
            systemPrompt: $this->systemPrompt,
            images: $images ?? $this->images,
            history: $this->history,
            temperature: $this->temperature,
            includeMaxTokensInPayload: $this->includeMaxTokensInPayload,
            jsonObject: $this->jsonObject,
            tools: $this->tools,
            toolChoice: $this->toolChoice,
            idleTimeoutSeconds: $this->idleTimeoutSeconds,
        );
    }
}
