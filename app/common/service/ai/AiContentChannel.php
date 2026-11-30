<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * `ai_content`（AI 标注与建议、AI 内容插件）的出站通道（，照 v10 `application/common/util/AiProvider.php:17-63`
 * 与插件 `addons/aicontent/service/models/*Model.php` 的 `API_URL`）。
 *
 * 站长在「AI 内容」设置里填的是 v10 形态的键：`provider`、`model`、`api_base`、`api_key`、`timeout`、`max_tokens`。本类把它们换算成
 * v11 任务台账用的通道（`driver`/`endpoint`/`secret`/`model`/`timeout_seconds`/`max_output_tokens`）：
 *
 * 1. 密钥取 `api_key`，空则取 `secret`（v11 运行时旧键，迁移两处同值）；`use_ai_search_credentials` 打开时，密钥与 `api_base`
 *    为空就继承 `ai_search` 的（v10 `AiProvider.php:34-45`）。
 * 2. 仍没有密钥 → 整条通道用全局 `ai`（{@see AiJobService} 的既有回退）。
 * 3. 单次输出上限一律取 `max_tokens`（两种情形都是）。
 * 4. 有密钥：`provider` 决定驱动（claude → anthropic、gemini → gemini、其余 OpenAI 兼容）；地址取 `api_base` + 后缀，其次
 *    `ai_content.endpoint`，都空用 v10 插件的内置地址 {@see ENDPOINTS}。
 */
final class AiContentChannel
{
    /** v10 插件六个模型类的 `API_URL`（Gemini 为 `API_BASE`，按模型拼 `<model>:generateContent`）。 */
    public const ENDPOINTS = [
        'claude'   => 'https://api.anthropic.com/v1/messages',
        'openai'   => 'https://api.openai.com/v1/chat/completions',
        'gemini'   => 'https://generativelanguage.googleapis.com/v1beta/models/',
        'deepseek' => 'https://api.deepseek.com/chat/completions',
        'qwen'     => 'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions',
        'glm'      => 'https://open.bigmodel.cn/api/paas/v4/chat/completions',
    ];

    /** v10 插件各模型类 `getAvailableModels()`（id => 显示名，顺序照 v10）。 */
    public const MODELS = [
        'claude' => [
            'claude-opus-4-6'           => 'Claude Opus 4.6 (Most powerful)',
            'claude-sonnet-4-6'         => 'Claude Sonnet 4.6 (Balanced)',
            'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5 (Fast & cheap)',
        ],
        'openai' => [
            'gpt-4o'        => 'GPT-4o (Latest)',
            'gpt-4o-mini'   => 'GPT-4o Mini (Fast)',
            'gpt-4-turbo'   => 'GPT-4 Turbo',
            'gpt-3.5-turbo' => 'GPT-3.5 Turbo (Economical)',
        ],
        'gemini' => [
            'gemini-2.0-flash' => 'Gemini 2.0 Flash (Fast)',
            'gemini-1.5-pro'   => 'Gemini 1.5 Pro (Powerful)',
            'gemini-1.5-flash' => 'Gemini 1.5 Flash (Economical)',
        ],
        'deepseek' => [
            'deepseek-chat'     => 'DeepSeek Chat (V3)',
            'deepseek-reasoner' => 'DeepSeek Reasoner (R1)',
        ],
        'qwen' => [
            'qwen-max'   => 'Qwen Max (Most powerful)',
            'qwen-plus'  => 'Qwen Plus (Balanced)',
            'qwen-turbo' => 'Qwen Turbo (Fast)',
            'qwen-long'  => 'Qwen Long (Long context)',
        ],
        'glm' => [
            'glm-4-plus'  => 'GLM-4 Plus (Most powerful)',
            'glm-4'       => 'GLM-4',
            'glm-4-flash' => 'GLM-4 Flash (Free tier)',
            'glm-4-air'   => 'GLM-4 Air (Cost-effective)',
        ],
    ];

    /** AI 任务单次超时上限（`ai.timeout_seconds` 的 max）。 */
    private const MAX_TIMEOUT_SECONDS = 120;

    private function __construct()
    {
    }

    public static function driverFor(string $provider): string
    {
        return match ($provider) {
            'claude' => AiDriverRegistry::DRIVER_ANTHROPIC,
            'gemini' => AiDriverRegistry::DRIVER_GEMINI,
            default  => AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE,
        };
    }

    /**
     * @param array<string, mixed> $content  `ai_content` scope
     * @param array<string, mixed> $base     `ai` scope
     * @param array<string, mixed> $aiSearch `ai_search` scope
     *
     * @return array<string, mixed> 与 `ai` 同键名的通道配置（另保留 `ai_content` 自己的预算等键）
     */
    public static function resolve(array $content, array $base, array $aiSearch): array
    {
        $secret  = trim((string) ($content['api_key'] ?? ''));
        $secret  = $secret !== '' ? $secret : trim((string) ($content['secret'] ?? ''));
        $apiBase = rtrim(trim((string) ($content['api_base'] ?? '')), '/');
        if ((bool) ($content['use_ai_search_credentials'] ?? false)) {
            $secret  = $secret  !== '' ? $secret : trim((string) ($aiSearch['api_key'] ?? ''));
            $apiBase = $apiBase !== '' ? $apiBase : rtrim(trim((string) ($aiSearch['api_base'] ?? '')), '/');
        }

        foreach (['prompt_template', 'prompt_version'] as $key) {
            if (($content[$key] ?? '') === '') {
                $content[$key] = $base[$key] ?? '';
            }
        }
        // 单次输出上限照 v10 一律取 `max_tokens`（设置页只有这一项；`max_output_tokens` 是 v11 旧键，不在页面上）。
        $content['max_output_tokens'] = (int) ($content['max_tokens'] ?? 800);

        if ($secret === '') {
            foreach (['driver', 'endpoint', 'secret', 'model', 'timeout_seconds'] as $key) {
                $content[$key] = $base[$key] ?? ($content[$key] ?? '');
            }

            return $content;
        }

        $provider = (string) ($content['provider'] ?? 'openai');
        $endpoint = match (true) {
            $apiBase !== '' => $apiBase . match ($provider) {
                'claude' => '/messages',
                'gemini' => '/models/',
                default  => '/chat/completions',
            },
            trim((string) ($content['endpoint'] ?? '')) !== '' => trim((string) $content['endpoint']),
            default                                            => self::ENDPOINTS[$provider] ?? self::ENDPOINTS['openai'],
        };
        $model = trim((string) ($content['model'] ?? ''));

        return [
            'driver'          => self::driverFor($provider),
            'endpoint'        => $endpoint,
            'secret'          => $secret,
            'model'           => $model !== '' ? $model : (string) ($base['model'] ?? ''),
            'timeout_seconds' => min(self::MAX_TIMEOUT_SECONDS, max(1, (int) ($content['timeout'] ?? 30))),
        ] + $content;
    }
}
