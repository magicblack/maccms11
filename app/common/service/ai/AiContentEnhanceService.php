<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use think\facade\Db;
use Throwable;

/**
 * 编辑页普通文本字段的 AI 润色：
 *
 * - {@see status()}：v10 `Aicontent::viewFilter()` 只在插件已启用、且默认服务商填了密钥时才往编辑页注入「✨ AI」按钮；
 *   v11 编辑页按这里的 `available` 决定显示与否（插件 `aicontent` 已启用 + `ai_content` 通道有密钥与地址）。
 * - {@see enhance()}：v10 `Api::enhance`（`controller/Api.php:233-261`）+ `ContentGenerator::enhance()`（`service/ContentGenerator.php:49-71`），
 *   提示词逐字照搬，按 `ai_content.language` 指定输出语言；每位管理员每分钟 30 次（v10 每会话 30 次）；不记任务（v10 同）。
 */
final class AiContentEnhanceService
{
    public const PLUGIN_SLUG = 'aicontent';

    public const PER_MINUTE = 30;

    /** 同编辑器 AI 代理 {@see EditorAssistService::MAX_PROMPT_LENGTH}。 */
    public const MAX_DRAFT_LENGTH = 32000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AiJobService $aiJobService,
        private readonly AiBudgetGuard $budgetGuard,
        private readonly AiDriverInterface $driver,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @return array{available: bool}
     */
    public function status(): array
    {
        return ['available' => $this->pluginEnabled() && $this->configured($this->aiJobService->scopeConfigFor(AiTaskBoardService::SCOPE))];
    }

    /**
     * @return array{text: string}
     *
     * @throws ApiException plugin_not_enabled|too_many_requests|validation_failed|assistant_no_key|ai_daily_quota_exceeded|assistant_upstream_failed
     */
    public function enhance(int $adminId, string $draft, string $field, string $title, string $contentType): array
    {
        if (!$this->pluginEnabled()) {
            throw new ApiException(ErrorCode::PluginNotEnabled);
        }
        $this->rateLimiter->assert('ai_content_enhance', 'a:' . $adminId, self::PER_MINUTE, 60);

        $draft = trim($draft);
        if ($draft === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg = $this->aiJobService->scopeConfigFor(AiTaskBoardService::SCOPE);
        if (!$this->configured($cfg)) {
            throw new ApiException(ErrorCode::AssistantNoKey);
        }
        $this->budgetGuard->assertDailyCallBudget(AiTaskBoardService::SCOPE);

        $prompt = self::buildPrompt($draft, $field, $title, $contentType, (string) ($this->configService->get('ai_content')['language'] ?? 'zh-cn'));

        try {
            $result = $this->driver->complete(new AiCompletionRequest(
                endpoint: (string) $cfg['endpoint'],
                secret: (string) $cfg['secret'],
                model: (string) $cfg['model'],
                prompt: $prompt,
                maxOutputTokens: $this->budgetGuard->clampOutputTokens((int) $cfg['max_output_tokens'], AiTaskBoardService::SCOPE),
                timeoutSeconds: (float) $cfg['timeout_seconds'],
                driver: (string) $cfg['driver'],
            ));
        } catch (AiTestEnvironmentBlockedException $e) {
            throw $e;
        } catch (Throwable) {
            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }
        $this->budgetGuard->recordSpend($this->budgetGuard->costForOutputTokens($result->outputTokens, AiTaskBoardService::SCOPE), AiTaskBoardService::SCOPE);

        $text = trim($result->text);
        if ($text === '') {
            throw new ApiException(ErrorCode::AssistantUpstreamFailed);
        }

        return ['text' => $text];
    }

    /**
     * v10 `ContentGenerator::enhance()` 的提示词：`field=content` 为 full description，否则 short summary；文章为 article，其余（影片、专题）
     * 为 video/film；`language` 以 `zh` 开头写中文，否则 `Write in <大写语言码>.`。
     */
    public static function buildPrompt(string $draft, string $field, string $title, string $contentType, string $language): string
    {
        $typeLabel       = $contentType === 'article' ? 'article' : 'video/film';
        $fieldLabel      = $field       === 'content' ? 'full description' : 'short summary';
        $langInstruction = str_starts_with($language, 'zh') ? 'Write in Chinese (中文).' : 'Write in ' . strtoupper($language) . '.';

        return "You are a professional content editor for a media platform.\n\n"
            . "The user has written a draft {$fieldLabel} for a {$typeLabel}"
            . ($title !== '' ? " titled \"{$title}\"" : '') . ".\n\n"
            . "Draft:\n{$draft}\n\n"
            . 'Please enhance this draft: fix grammar, improve clarity, make it more engaging and professional. '
            . "Keep the same meaning and approximate length. {$langInstruction} "
            . 'Return ONLY the enhanced text with no explanation, no quotes, no prefix.';
    }

    private function pluginEnabled(): bool
    {
        /** @var int|string|null $status */
        $status = Db::name('plugin')->where('slug', self::PLUGIN_SLUG)->value('status');

        return $status !== null && (int) $status === 2;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function configured(array $cfg): bool
    {
        return (string) $cfg['secret'] !== '' && (string) $cfg['endpoint'] !== '';
    }
}
