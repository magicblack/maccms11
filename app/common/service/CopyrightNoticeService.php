<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 版权提示页。
 *
 * v10：`vod_copyright=1` 且 `app.copyright_status` 等于当前页的模式（2 详情、3 播放、4 iframe 播放）时，
 * 该页改渲染 `vod/copyright` 提示页（正文 = `【片名】` + `copyright_notice`，有跳转地址时 3 秒后跳转），
 * 其余情况页面照常。模式 4 对应独立播放器页 `/vod/player/{id}/{sid}/{nid}`。
 */
final class CopyrightNoticeService
{
    public const PHASE_DETAIL = 2;
    public const PHASE_PLAY   = 3;
    public const PHASE_PLAYER = 4;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function status(): int
    {
        return (int) $this->configService->get('site')['copyright_status'];
    }

    /**
     * @param array<string, mixed> $vod `VodPublicService` 展示形状（含 `copyright`）
     */
    public function shouldShow(array $vod, int $phase): bool
    {
        return (int) ($vod['copyright'] ?? 0) === 1 && $this->status() === $phase;
    }

    /**
     * 模板数据里的 `copyright` 块。
     *
     * @param array<string, mixed> $vod
     *
     * @return array{notice: string, jump_url: string, wait_seconds: int}
     */
    public function payload(array $vod): array
    {
        return [
            'notice'       => (string) $this->configService->get('site')['copyright_notice'],
            'jump_url'     => self::safeJumpUrl((string) ($vod['jump_url'] ?? '')),
            'wait_seconds' => 3,
        ];
    }

    /** 跳转地址只放行 http(s) 绝对地址与站内路径，避免 `javascript:` 之类被塞进 `href`（v10 无此限制，安全收紧）。 */
    private static function safeJumpUrl(string $url): string
    {
        return preg_match('#^(https?://|/(?!/))\S+$#i', $url) === 1 ? $url : '';
    }
}
