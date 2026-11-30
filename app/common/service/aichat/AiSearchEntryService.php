<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\ConfigService;
use app\Request;

/**
 * 前台 AI 搜索入口开关。
 *
 * - {@see enabled()} = `ai_search.enabled`；{@see sessionsEnabled()} = 同时开了 `responses_enabled`（会话才会落库）。
 *   这两个布尔值由 `ThemeExtension::getGlobals()` 交给所有主题（`ai_search_enabled` / `ai_sessions_enabled`），不暴露其它配置。
 * - kanju 的 AI 页面（`/ai-chat`、`/ai-chat/:id`、`/ai-search`）在关闭时 302 到普通搜索：kanju 首页最主要的搜索框就通往 AI，
 *   关着 AI 还渲染 AI 壳等于给访客一套假的 AI 流程。**default 与 v10 兼容主题不变**，`/ai-chat` 仍按 v10「页面总是渲染」
 *   （`docs/contracts/ai-chat.md`「对话页」），所以只对 kanju 生效（与 `Index` 按 `activeTemplatePack === 'kanju'` 加数据同一做法）。
 */
final class AiSearchEntryService
{
    public const KANJU_PACK = 'kanju';

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function enabled(): bool
    {
        return (bool) $this->configService->get('ai_search')['enabled'];
    }

    public function sessionsEnabled(): bool
    {
        $cfg = $this->configService->get('ai_search');

        return (bool) $cfg['enabled'] && (bool) $cfg['responses_enabled'];
    }

    /**
     * `/ai-chat`、`/ai-search`：kanju 且 AI 关闭时返回普通搜索地址（带语言前缀与 `wd`，也认 `q`），其余情况 null（照常渲染）。
     */
    public function offRedirect(Request $request, string $lang): ?string
    {
        if (self::activePack($request, $this->configService) !== self::KANJU_PACK || $this->enabled()) {
            return null;
        }
        $wd = trim((string) $request->param('wd', ''));
        if ($wd === '') {
            $wd = trim((string) $request->param('q', ''));
        }

        return $this->searchUrl($wd, $lang);
    }

    /**
     * `/ai-chat/:id`：kanju 且 AI 关闭 → 普通搜索；AI 开着但会话不落库（`responses_enabled=false`）→ `/ai-chat`
     * （AI 搜索本身可用，只是没有会话可看）。其余情况 null。
     */
    public function sessionRedirect(Request $request, string $lang): ?string
    {
        if (self::activePack($request, $this->configService) !== self::KANJU_PACK) {
            return null;
        }
        if (!$this->enabled()) {
            return $this->searchUrl('', $lang);
        }
        if (!$this->sessionsEnabled()) {
            return $this->langPrefix($lang) . '/ai-chat';
        }

        return null;
    }

    /** 本次请求生效的模板包（站群域名可能另绑，同 `Index::activeTemplatePack()`）；未配置时为 `default`。 */
    private static function activePack(Request $request, ConfigService $configService): string
    {
        $pack = $request->activeTemplatePack ?? (string) $configService->get('template')['active'];

        return $pack !== '' ? $pack : 'default';
    }

    private function searchUrl(string $wd, string $lang): string
    {
        $url = $this->langPrefix($lang) . '/search';
        $wd  = trim($wd);

        return $wd === '' ? $url : $url . '?' . http_build_query(['wd' => $wd], '', '&', PHP_QUERY_RFC3986);
    }

    /** 非默认语言带 `/{lang}` 前缀（同前台其它页面的地址规则）。 */
    private function langPrefix(string $lang): string
    {
        $default = (string) $this->configService->get('lang')['default'];

        return $lang === '' || $lang === $default ? '' : '/' . $lang;
    }
}
