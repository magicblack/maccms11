<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;

/**
 * `AiDriverInterface` 的生产实现（阶段 16「AI 与数据分析」计划任务包
 * 16C，v11 取舍 4「AI 密钥走 SecretMask；出站请求走 SafeHttpClient」）：
 * 出站前先经 `SafeHttpClient::validateForSend()` 做协议白名单 + 目标 IP
 * 黑名单校验（同 `app\common\service\seo\SeoPushService` 的既定做法），
 * 真正的 POST 由可注入的 `AiOutboundTransportInterface`（默认
 * `CurlAiTransport`，测试环境护栏见该类文档）完成。
 *
 * 请求/响应形状固定为 OpenAI 兼容的 `chat/completions`（
 * `AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE` 唯一登记的驱动代码）：
 * `{"model":..., "messages":[{"role":"user","content":<prompt>}],
 * "max_tokens":<maxOutputTokens>}`，响应取
 * `choices[0].message.content` 与 `usage.completion_tokens`。
 *
 * 密钥（`$request->secret`）只出现在 `Authorization` 请求头里，从不写入
 * 任何异常消息/日志——`NetworkException`/`AiResponseInvalidException` 的
 * message 只包含 URL 与状态码/错误原因，不回显请求头（v11 取舍 4「AI
 * 密钥……日志、报错……不得出现明文」）。
 *
 * ：OpenAI 兼容驱动支持工具调用（请求 `tools`/`tool_choice`/工具轮次，响应 `message.tool_calls`）与
 * 流式输出（`stream()`，`stream: true` + `stream_options.include_usage`，按 `AiSseStreamParser` 解析）。其它驱动按
 * `AiDriverRegistry` 能力位在出站前抛 `AiCapabilityUnsupportedException`。
 */
final class AiClient implements AiStreamingDriverInterface
{
    /** 连接超时固定 5 秒（同 `SafeHttpClient::DEFAULT_CONNECT_TIMEOUT`）；总超时用调用方传入的 `timeoutSeconds`（config.ai.timeout_seconds，v11 取舍 2「单次超时」）。 */
    private const CONNECT_TIMEOUT_SECONDS = 5.0;

    public function __construct(
        private readonly SafeHttpClient $safeHttpClient,
        private readonly AiOutboundTransportInterface $transport = new CurlAiTransport(),
        private readonly AiStreamTransportInterface $streamTransport = new CurlAiTransport(),
    ) {
    }

    /**
     * @throws \app\common\service\http\BlockedUrlException
     * @throws NetworkException
     * @throws AiResponseInvalidException
     * @throws AiTestEnvironmentBlockedException
     */
    public function complete(AiCompletionRequest $request): AiCompletionResult
    {
        if ($request->usesTools() && !AiDriverRegistry::supportsTools($request->driver)) {
            throw new AiCapabilityUnsupportedException($request->driver, 'tools');
        }

        $gemini        = $request->driver === AiDriverRegistry::DRIVER_GEMINI;
        $endpoint      = $gemini ? self::geminiUrl($request->endpoint, $request->model) : $request->endpoint;
        [, $host, $ip] = $this->safeHttpClient->validateForSend($endpoint);

        $payload = $gemini ? $this->geminiPayload($request) : $this->payload($request);
        $headers = self::headers($request);

        $response = $this->transport->send(
            $endpoint,
            $host,
            $ip,
            $headers,
            $payload,
            self::CONNECT_TIMEOUT_SECONDS,
            $request->timeoutSeconds,
        );

        if ($response->status >= 400 && $response->status < 500) {
            throw NetworkException::clientError($endpoint, $response->status);
        }
        if ($response->status >= 500) {
            throw NetworkException::serverError($endpoint, $response->status);
        }

        /** @var mixed $body */
        $body = json_decode($response->body, true);
        if (!is_array($body)) {
            throw new AiResponseInvalidException('AI 响应不是合法 JSON');
        }

        /** @var mixed $text */
        $text = match ($request->driver) {
            AiDriverRegistry::DRIVER_ANTHROPIC => $body['content'][0]['text']                           ?? null,
            AiDriverRegistry::DRIVER_GEMINI    => $body['candidates'][0]['content']['parts'][0]['text'] ?? null,
            default                            => $body['choices'][0]['message']['content']             ?? null,
        };
        // ：带了 tools 时模型可以只给 tool_calls、content 为 null；没带 tools 时口径不变（正文必须非空）。
        $toolCalls = $request->tools !== [] ? self::toolCalls($body['choices'][0]['message']['tool_calls'] ?? null) : [];
        if ((!is_string($text) || $text === '') && $toolCalls === []) {
            throw new AiResponseInvalidException('AI 响应缺少 choices[0].message.content');
        }

        $outputTokens = (int) ($body['usage']['output_tokens'] ?? $body['usage']['completion_tokens'] ?? $body['usageMetadata']['candidatesTokenCount'] ?? 0);
        $finish       = $body['choices'][0]['finish_reason'] ?? $body['stop_reason'] ?? $body['candidates'][0]['finishReason'] ?? null;

        return new AiCompletionResult(is_string($text) ? $text : '', $outputTokens, $toolCalls, is_string($finish) ? $finish : null);
    }

    /**
     * ：流式调用（只支持 OpenAI 兼容驱动，见 `AiDriverRegistry::CAPABILITIES`）。整体墙钟上限是
     * `timeoutSeconds`，空闲上限是 `idleTimeoutSeconds`；收到过事件之后的任何网络失败都包成
     * `AiStreamInterruptedException`（带已收到的用量），之前的照常抛 `NetworkException`。
     *
     * @throws \app\common\service\http\BlockedUrlException
     * @throws NetworkException
     * @throws AiStreamInterruptedException
     * @throws AiResponseInvalidException
     * @throws AiCapabilityUnsupportedException
     * @throws AiTestEnvironmentBlockedException
     */
    public function stream(AiCompletionRequest $request, callable $onEvent): AiCompletionResult
    {
        if (!AiDriverRegistry::supportsStreaming($request->driver)) {
            throw new AiCapabilityUnsupportedException($request->driver, 'stream');
        }
        if ($request->usesTools() && !AiDriverRegistry::supportsTools($request->driver)) {
            throw new AiCapabilityUnsupportedException($request->driver, 'tools');
        }

        [, $host, $ip] = $this->safeHttpClient->validateForSend($request->endpoint);

        $parser = new AiSseStreamParser($onEvent);
        try {
            $status = $this->streamTransport->stream(
                $request->endpoint,
                $host,
                $ip,
                self::headers($request),
                $this->payload($request, true),
                self::CONNECT_TIMEOUT_SECONDS,
                $request->timeoutSeconds,
                $request->idleTimeoutSeconds,
                static function (string $chunk) use ($parser): void {
                    $parser->feed($chunk);
                },
            );
        } catch (NetworkException $e) {
            if ($parser->receivedAny()) {
                throw new AiStreamInterruptedException($parser->result(), $e);
            }
            throw $e;
        }

        if ($status >= 400 && $status < 500) {
            throw NetworkException::clientError($request->endpoint, $status);
        }
        if ($status >= 500) {
            throw NetworkException::serverError($request->endpoint, $status);
        }

        $parser->finish();

        return $parser->result();
    }

    /** @return array<string, string> */
    private static function headers(AiCompletionRequest $request): array
    {
        return match ($request->driver) {
            AiDriverRegistry::DRIVER_ANTHROPIC => ['Content-Type' => 'application/json', 'x-api-key' => $request->secret, 'anthropic-version' => '2023-06-01'],
            // ：v10 `GeminiModel` 把密钥放在 `?key=`，会进访问日志与错误信息；v11 放请求头（安全偏离）。
            AiDriverRegistry::DRIVER_GEMINI => ['Content-Type' => 'application/json', 'x-goog-api-key' => $request->secret],
            default                         => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $request->secret],
        };
    }

    /**
     * 非流式响应里的 `message.tool_calls`（OpenAI 兼容形状）。
     *
     * @return list<AiToolCall>
     */
    private static function toolCalls(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $calls = [];
        foreach ($raw as $call) {
            if (!is_array($call) || !is_array($call['function'] ?? null) || !is_string($call['function']['name'] ?? null)) {
                continue;
            }
            $args    = $call['function']['arguments'] ?? '';
            $calls[] = new AiToolCall(
                is_string($call['id'] ?? null) ? $call['id'] : '',
                $call['function']['name'],
                is_string($args) ? $args : (string) json_encode($args, JSON_UNESCAPED_UNICODE),
            );
        }

        return $calls;
    }

    /**
     * Gemini 地址（照 v10 `GeminiModel::generate()`）：`endpoint` 是 `.../models/` 基址时拼 `<model>:generateContent`；已经是完整地址
     * （含 `:generateContent`）时原样。
     */
    private static function geminiUrl(string $endpoint, string $model): string
    {
        if (str_contains($endpoint, ':generateContent')) {
            return $endpoint;
        }

        return rtrim($endpoint, '/') . '/' . rawurlencode($model) . ':generateContent';
    }

    /**
     * Gemini `generateContent` 请求体（照 v10 `AiProvider::buildRequest()` gemini 分支）：没有 system 角色，system 文本拼在用户文本前；
     * 历史轮次的 assistant 映射为 `model`。
     */
    private function geminiPayload(AiCompletionRequest $request): string
    {
        $contents = [];
        foreach ($request->history as $turn) {
            $contents[] = ['role' => $turn['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $turn['content']]]];
        }
        $text       = $request->systemPrompt !== null && $request->systemPrompt !== '' ? $request->systemPrompt . "\n\n" . $request->prompt : $request->prompt;
        $contents[] = ['role' => 'user', 'parts' => [['text' => $text]]];

        $generation = ['maxOutputTokens' => $request->maxOutputTokens];
        if ($request->temperature !== null) {
            $generation['temperature'] = $request->temperature;
        }

        return (string) json_encode(['contents' => $contents, 'generationConfig' => $generation], JSON_UNESCAPED_UNICODE);
    }

    private function payload(AiCompletionRequest $request, bool $stream = false): string
    {
        foreach ($request->images as $image) {
            if (!preg_match('/^(?:data:image\/[a-z0-9.+-]+;base64,[a-z0-9+\/=\r\n]+|https:\/\/[^\s]+)$/i', $image)) {
                throw new AiResponseInvalidException('AI 图片输入格式无效');
            }
        }

        if ($request->driver === AiDriverRegistry::DRIVER_ANTHROPIC) {
            $content = [['type' => 'text', 'text' => $request->prompt]];
            foreach ($request->images as $image) {
                $content[] = str_starts_with(strtolower($image), 'data:')
                    ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => (string) preg_replace('/^data:([^;]+);.*$/', '$1', $image), 'data' => (string) preg_replace('/^data:[^;]+;base64,/', '', $image)]]
                    : ['type' => 'image', 'source' => ['type' => 'url', 'url' => $image]];
            }

            $messages = [];
            foreach ($request->history as $turn) {
                $messages[] = ['role' => $turn['role'], 'content' => $turn['content']];
            }
            $messages[] = ['role' => 'user', 'content' => $content];

            return (string) json_encode([
                'model'      => $request->model,
                'system'     => $request->systemPrompt ?? '',
                'messages'   => $messages,
                'max_tokens' => $request->maxOutputTokens,
            ], JSON_UNESCAPED_UNICODE);
        }

        $messages = [];
        if ($request->systemPrompt !== null && $request->systemPrompt !== '') {
            $messages[] = ['role' => 'system', 'content' => $request->systemPrompt];
        }
        foreach ($request->history as $turn) {
            $messages[] = self::openAiTurn($turn);
        }

        $userContent = $request->prompt;
        if ($request->images !== []) {
            $userContent = [['type' => 'text', 'text' => $request->prompt]];
            foreach ($request->images as $image) {
                $userContent[] = ['type' => 'image_url', 'image_url' => ['url' => $image]];
            }
        }
        // ：工具循环的续轮（最后一条是工具结果）不再追加用户消息——prompt 为空串且没有图片时只发 history。
        if ($request->prompt !== '' || $request->images !== [] || $messages === []) {
            $messages[] = ['role' => 'user', 'content' => $userContent];
        }

        $payload = [
            'model'    => $request->model,
            'messages' => $messages,
        ];
        if ($request->includeMaxTokensInPayload) {
            $payload['max_tokens'] = $request->maxOutputTokens;
        }
        if ($request->temperature !== null) {
            $payload['temperature'] = $request->temperature;
        }
        if ($request->jsonObject) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        if ($request->tools !== []) {
            $payload['tools'] = array_map(static fn (array $tool): array => ['type' => 'function', 'function' => $tool], $request->tools);
        }
        if ($request->toolChoice !== null) {
            $payload['tool_choice'] = in_array($request->toolChoice, ['auto', 'none', 'required'], true)
                ? $request->toolChoice
                : ['type' => 'function', 'function' => ['name' => $request->toolChoice]];
        }
        if ($stream) {
            // include_usage：用量在最后一个 chunk 里给出，预算按它记账（AiStreamService）。
            $payload['stream']         = true;
            $payload['stream_options'] = ['include_usage' => true];
        }

        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    /**
     * 历史轮次的 OpenAI 兼容形状：普通轮次 `{role, content}`；工具调用轮次带 `tool_calls`（content 为空时给 null）；
     * 工具结果轮次 `{role: 'tool', tool_call_id, content}`。
     *
     * @param array{role: string, content: string, tool_calls?: array<int, array{id: string, name: string, arguments: string}>, tool_call_id?: string} $turn
     *
     * @return array<string, mixed>
     */
    private static function openAiTurn(array $turn): array
    {
        if (isset($turn['tool_calls'])) {
            return [
                'role'       => $turn['role'],
                'content'    => $turn['content'] !== '' ? $turn['content'] : null,
                'tool_calls' => array_map(static fn (array $call): array => [
                    'id'       => $call['id'],
                    'type'     => 'function',
                    'function' => ['name' => $call['name'], 'arguments' => $call['arguments']],
                ], array_values($turn['tool_calls'])),
            ];
        }
        if ($turn['role'] === 'tool') {
            return ['role' => 'tool', 'tool_call_id' => $turn['tool_call_id'] ?? '', 'content' => $turn['content']];
        }

        return ['role' => $turn['role'], 'content' => $turn['content']];
    }
}
