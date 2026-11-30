<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use think\facade\Log;
use Throwable;

/**
 * AI 搜索的外呼客户端（，v10 `AiChatService::requestOpenAiChat()`、`AiSearch::expandTerms()`、`AiEmbeddingService::httpEmbeddings()`）：
 * OpenAI 兼容的 `/chat/completions` 与 `/embeddings`，配置取 `ai_search` scope（`provider`、`api_key`、`api_base`、`model`、`timeout`）。
 *
 * 每个计费外呼先过**每请求上限**（`llm_call_cap`，缺省 3，对一次对话里的扩展词、回复、补充解读、外部参考、向量几类调用合计），再把成败记入熔断器——
 * 与 v10 `guardedLlmCall()` 同口径。`provider` 不是 `openai` 或 `api_key` 为空时一律不外呼、返回空。
 *
 * **偏离 v10**（类别 3，v10 明显缺陷）：v10 把「响应体非空」当成功，上游返回 401/429/500 的 JSON 错误体也算成功，熔断永远打不开；
 * 这里 HTTP 非 2xx（`SafeHttpClient` 抛网络异常）一律算失败。出站经 `SafeHttpClient`（SSRF 防护、响应体 2 MB 上限）。
 */
final class AiSearchLlm
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    private int $calls = 0;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $httpClient,
        private readonly AiChatLimiter $limiter,
    ) {
    }

    /** 新请求开始：每请求外呼计数清零。 */
    public function beginRequest(): void
    {
        $this->calls = 0;
    }

    public function configured(): bool
    {
        $cfg = $this->configService->get('ai_search');

        return strtolower(trim((string) $cfg['provider'])) === 'openai' && trim((string) $cfg['api_key']) !== '';
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     *
     * @return string 回复正文；未配置、被上限拦下、失败、无内容都返回空串
     */
    public function chat(array $messages, float $temperature, bool $jsonObject = false): string
    {
        if (!$this->configured()) {
            return '';
        }
        $cfg  = $this->configService->get('ai_search');
        $post = [
            'model'       => trim((string) $cfg['model']) !== '' ? trim((string) $cfg['model']) : 'gpt-4o-mini',
            'temperature' => $temperature,
            'messages'    => $messages,
        ];
        if ($jsonObject) {
            $post['response_format'] = ['type' => 'json_object'];
        }

        $body = $this->post('/chat/completions', $post);
        if ($body === null) {
            return '';
        }
        $json = json_decode($body, true);

        return is_array($json) && !empty($json['choices'][0]['message']['content']) ? trim((string) $json['choices'][0]['message']['content']) : '';
    }

    /**
     * @param array<int, string> $inputs
     *
     * @return array<int, array<int, float>>|null 与 `$inputs` 一一对应；任何环节失败返回 null
     */
    public function embeddings(array $inputs): ?array
    {
        if (!$this->configured() || $inputs === []) {
            return null;
        }
        $cfg   = $this->configService->get('ai_search');
        $model = trim((string) $cfg['embedding_model']) !== '' ? trim((string) $cfg['embedding_model']) : 'text-embedding-3-small';

        $body = $this->post('/embeddings', ['model' => $model, 'input' => array_values($inputs)]);
        if ($body === null) {
            return null;
        }
        $json = json_decode($body, true);
        if (!is_array($json) || !is_array($json['data'] ?? null) || $json['data'] === []) {
            return null;
        }
        $data = $json['data'];
        usort($data, static fn ($a, $b): int => (int) ($a['index'] ?? 0) <=> (int) ($b['index'] ?? 0));
        $vectors = [];
        foreach ($data as $item) {
            if (!is_array($item) || !is_array($item['embedding'] ?? null) || $item['embedding'] === []) {
                return null;
            }
            $vectors[] = array_map('floatval', $item['embedding']);
        }

        return count($vectors) === count($inputs) ? $vectors : null;
    }

    /**
     * 过每请求上限后发请求并记熔断；返回响应体，被拦/失败返回 null。
     *
     * @param array<string, mixed> $payload
     */
    private function post(string $path, array $payload): ?string
    {
        $cap = max(1, (int) $this->configService->get('ai_search')['llm_call_cap']);
        if ($this->calls >= $cap) {
            return null;
        }
        $this->calls++;

        $cfg  = $this->configService->get('ai_search');
        $base = rtrim(trim((string) $cfg['api_base']), '/');
        if ($base === '') {
            $base = 'https://api.openai.com/v1';
        }
        $timeout = (float) max(3, (int) $cfg['timeout']);

        $body = null;
        try {
            $response = $this->httpClient->post(
                $base . $path,
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
                ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . trim((string) $cfg['api_key'])],
                self::MAX_BYTES,
                min(5.0, $timeout),
                $timeout,
            );
            $body = $response->body !== '' ? $response->body : null;
        } catch (Throwable $e) {
            Log::warning('ai_search.llm_failed ' . $path . ' ' . $e->getMessage());
        }
        $this->limiter->recordLlmCall($body !== null);

        return $body;
    }
}
