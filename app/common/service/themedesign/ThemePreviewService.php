<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

use app\common\service\ConfigService;
use app\common\util\Clock;

/**
 * 预览令牌的密钥与时钟接线。密码学部分在
 * {@see ThemePreviewToken}，本类只负责「密钥从哪来、现在几点」。
 *
 * 密钥存 `config.template.design_preview_secret`（`secret` 字段，读取掩码），
 * 与后台登录令牌密钥相互独立（设计文档要求不复用）。做法参照
 * `MailUnsubscribeTokenService::secret()`：**签发**时为空则随机生成并写回；
 * **校验**时为空直接判无效、不生成——校验在公开的前台请求上发生，不应让任何
 * 匿名请求触发配置写入。
 *
 * 已知窗口（同 `MailUnsubscribeTokenService` 的既有口径）：全新部署后的第一次
 * 签发，若两个管理员请求并发首次生成，后写入者生效，先签出的令牌会失效；
 * 之后密钥恒非空，不再有这个窗口。后果只是预览链接需要重新取一次。
 */
final class ThemePreviewService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    public function issue(string $theme): array
    {
        $issued = ThemePreviewToken::issue($theme, $this->secretForIssue(), $this->now());
        if ($issued === null) {
            // 调用方（`ThemeDesignService`）只传已通过 `TemplateListService::isValidName()` 的目录名，
            // 清洗后不可能为空；防御性兜底，不让它变成空令牌。
            throw new \InvalidArgumentException('预览令牌的主题名不合法');
        }

        return $issued;
    }

    public function verify(string $token, string $theme): bool
    {
        $secret = (string) $this->configService->get('template')['design_preview_secret'];

        return ThemePreviewToken::verify($token, $theme, $secret, $this->now());
    }

    private function secretForIssue(): string
    {
        $secret = (string) $this->configService->get('template')['design_preview_secret'];
        if ($secret !== '') {
            return $secret;
        }

        $secret = bin2hex(random_bytes(32));
        $this->configService->update('template', ['design_preview_secret' => $secret]);

        return $secret;
    }

    private function now(): int
    {
        return (int) $this->clock->now();
    }
}
