<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use think\facade\Log;
use Throwable;

/**
 * 编辑器 AI 写作/续写代理。对应
 * `v10 application/admin/controller/Upload.php:46-113`
 * （`ueditorAi()`）+ `application/common/util/UeditorAiProxy.php`，详细
 * v10 依据见 。
 *
 * **凭据只读 `ai_seo` scope**，不读 `admin_assistant`，两者互不影响
 * （issue 正文「验收标准」第 7 条）。**CSRF 令牌流程不照搬**
 * （v10 `fetch_csrf`/Cookie）：v11 `AdminAuth` 的 Bearer 鉴权已覆盖跨站
 * 伪造面（类别 1 偏离）。
 *
 * **provider 分流**（v10 `UeditorAiProxy` 同分支逻辑）：`claude`/
 * `anthropic` 走 Anthropic 形状（`max_tokens` 固定 4096，`system` 字段
 * 仅在 `system_prompt`/`user_prompt` 均非空时单列，否则按
 * `AiClient` 既有行为传空字符串）；其余按 OpenAI 兼容形状
 * （`temperature=0.7`，不传 `max_tokens`，经
 * `AiCompletionRequest::$includeMaxTokensInPayload=false` 实现）。
 *
 * **限速**：固定 30 次/60 秒，按管理员 ID 计窗，不做成配置（照抄 v10）。
 *
 * **日志**：同 `AdminAssistantService::logOutcome()`，只记
 * `admin_id`/`provider`/`result`，不记提示词正文与密钥。
 */
final class EditorAssistService
{
    public const CONFIG_SCOPE          = 'ai_seo';
    public const RATE_DOMAIN           = 'admin_editor_assist';
    public const RATE_WINDOW_SECONDS   = 60;
    public const RATE_LIMIT_PER_WINDOW = 30;
    public const MAX_PROMPT_LENGTH     = 32000;
    public const ANTHROPIC_MAX_TOKENS  = 4096;
    public const OPENAI_TEMPERATURE    = 0.7;
    public const MIN_TIMEOUT_SECONDS   = 5.0;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiDriverInterface $driver,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @return array{text: string}
     *
     * @throws ApiException editor_ai_disabled、assistant_no_key、
     *                       validation_failed、too_many_requests、
     *                       assistant_upstream_failed
     */
    public function generate(int $adminId, string $rawSystemPrompt, string $rawUserPrompt): array
    {
        $cfg = $this->configService->get(self::CONFIG_SCOPE);

        if (!(bool) $cfg['enabled']) {
            throw new ApiException(ErrorCode::EditorAiDisabled);
        }
        if ((string) $cfg['api_key'] === '') {
            throw new ApiException(ErrorCode::AssistantNoKey);
        }

        $this->rateLimiter->assert(self::RATE_DOMAIN, (string) $adminId, self::RATE_LIMIT_PER_WINDOW, self::RATE_WINDOW_SECONDS);

        $systemPrompt = self::truncate(trim($rawSystemPrompt));
        $userPrompt   = self::truncate(trim($rawUserPrompt));

        if ($systemPrompt === '' && $userPrompt === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $driverCode   = (string) $cfg['provider'] === 'claude' ? AiDriverRegistry::DRIVER_ANTHROPIC : AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE;
        $endpointTail = $driverCode               === AiDriverRegistry::DRIVER_ANTHROPIC ? '/messages' : '/chat/completions';
        $bothNonEmpty = $systemPrompt !== '' && $userPrompt !== '';

        $systemForRequest = $driverCode === AiDriverRegistry::DRIVER_ANTHROPIC
            ? ($bothNonEmpty ? $systemPrompt : null)
            : ($systemPrompt !== '' ? $systemPrompt : null);

        $request = new AiCompletionRequest(
            endpoint: rtrim((string) $cfg['api_base'], '/') . $endpointTail,
            secret: (string) $cfg['api_key'],
            model: (string) $cfg['model'],
            prompt: $userPrompt,
            maxOutputTokens: self::ANTHROPIC_MAX_TOKENS,
            timeoutSeconds: max(self::MIN_TIMEOUT_SECONDS, (float) $cfg['timeout']),
            driver: $driverCode,
            systemPrompt: $systemForRequest,
            temperature: $driverCode === AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE ? self::OPENAI_TEMPERATURE : null,
            includeMaxTokensInPayload: $driverCode !== AiDriverRegistry::DRIVER_OPENAI_COMPATIBLE,
        );

        try {
            $result = $this->driver->complete($request);
        } catch (AiTestEnvironmentBlockedException $e) {
            // 测试环境护栏：不是服务商失败，原样抛出让调用方看到真因。
            throw $e;
        } catch (NetworkException|AiResponseInvalidException|BlockedUrlException) {
            $this->logOutcome($adminId, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        } catch (Throwable) {
            $this->logOutcome($adminId, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        $text = trim($result->text);
        if ($text === '') {
            $this->logOutcome($adminId, $driverCode, 'fail');

            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        $this->logOutcome($adminId, $driverCode, 'ok');

        return ['text' => $text];
    }

    private static function truncate(string $text): string
    {
        return mb_strlen($text) > self::MAX_PROMPT_LENGTH ? mb_substr($text, 0, self::MAX_PROMPT_LENGTH) : $text;
    }

    private function logOutcome(int $adminId, string $provider, string $result): void
    {
        Log::record(sprintf('admin_editor_assist admin_id=%d provider=%s result=%s', $adminId, $provider, $result), 'info');
    }
}
