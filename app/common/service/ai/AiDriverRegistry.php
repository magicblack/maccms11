<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * AI 驱动显式注册表（阶段 16「AI 与数据分析」计划任务包 16C，v11 取舍 3
 * 「可用模型走显式注册表，不由配置值拼类名」，照抄
 * `app\common\service\sms\SmsDriverRegistry`/
 * `app\common\service\mail\MailDriverRegistry` 的同一思路）。
 *
 * `config.ai.driver` 只能是本表登记过的代码，`ConfigService::update()`
 * 保存前校验（`assertAiDriverRegistered()`），`AiJobService::enqueue()`
 * 在真正入队前再防御性复检一次（同 `SmsService::deliver()` 对
 * `SmsDriverRegistry` 的双重校验思路）——未登记一律 `ai_driver_invalid`，
 * 不写库、不会拼出任意类名。
 *
 * 首批只登记一个通用驱动代码：`openai_compatible`（OpenAI 兼容的
 * chat/completions HTTP JSON 接口形状，2026 年主流 AI 服务商——包括多数
 * 国内厂商——普遍提供这种兼容端点）。生产实现全部收在
 * `app\common\service\ai\AiClient`；未来如需接入形状不同的服务商
 * （非 HTTP JSON、或字段结构不同），在这里新增一个代码 + 对应分支即可，
 * 不改调用方。
 */
final class AiDriverRegistry
{
    public const DRIVER_OPENAI_COMPATIBLE = 'openai_compatible';
    public const DRIVER_ANTHROPIC         = 'anthropic';

    /** ：Google Gemini `generateContent`（照 v10 插件 `GeminiModel`，凭据放请求头 `x-goog-api-key`）。 */
    public const DRIVER_GEMINI = 'gemini';

    /** @var array<int, string> */
    public const DRIVERS = [
        self::DRIVER_OPENAI_COMPATIBLE,
        self::DRIVER_ANTHROPIC,
        self::DRIVER_GEMINI,
    ];

    /**
     * ：各驱动的能力位。`stream` = 实现了 `AiStreamingDriverInterface::stream()`；`tools` = 请求可带
     * `tools`/工具轮次、响应能解出 `tool_calls`。Anthropic 与 Gemini 的流式事件与工具调用形状和 OpenAI 兼容端点不同，
     * 暂未实现，调用方据此降级（不带工具、走非流式 `complete()`）。
     *
     * @var array<string, array{stream: bool, tools: bool}>
     */
    public const CAPABILITIES = [
        self::DRIVER_OPENAI_COMPATIBLE => ['stream' => true, 'tools' => true],
        self::DRIVER_ANTHROPIC         => ['stream' => false, 'tools' => false],
        self::DRIVER_GEMINI            => ['stream' => false, 'tools' => false],
    ];

    private function __construct()
    {
    }

    public static function isRegistered(string $driver): bool
    {
        return in_array($driver, self::DRIVERS, true);
    }

    public static function supportsStreaming(string $driver): bool
    {
        return self::CAPABILITIES[$driver]['stream'] ?? false;
    }

    public static function supportsTools(string $driver): bool
    {
        return self::CAPABILITIES[$driver]['tools'] ?? false;
    }
}
