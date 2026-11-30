<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\pagebuilder\PageBuilderPreviewBridge;
use app\common\service\TemplateListService;
use app\common\service\themedesign\PreviewLinkScript;
use app\common\service\themedesign\ThemePreviewService;
use app\Request;
use Closure;
use think\Response;

/**
 * 主题设计器的前台预览态识别。
 *
 * 请求带 `td_preview=1&td_theme={dir}&td_pt={令牌}` 且令牌有效（签名正确、未过期、主题与
 * `td_theme` 一致）、`{dir}` 是现存模板包时，写入 `$request->themeDesignPreview` 并把
 * `$request->activeTemplatePack` 改为该包，让预览能看一个当前并未生效的主题。令牌缺失、
 * 过期、主题不匹配、被篡改一律**忽略**（v10 同口径）：请求当作普通访问，按线上模板渲染，
 * 不报错、不提示——前台访客拿到一个坏链接不该看到后台概念。
 *
 * 预览态下响应不得被任何共享缓存留存：`Cache-Control: no-store` 与
 * `X-Robots-Tag: noindex, nofollow`（令牌在 URL 里，且内容是未发布的草稿）；页面缓存层
 * 由 `PageCacheGate::remember()` 读 `themeDesignPreview` 后旁路。
 *
 * 预览态的 HTML 响应注入链接改写脚本，见 {@see PreviewLinkScript}。
 * URL 另带 `td_pb_edit=1` 时（只有 Page Builder 搭建器画布这样请求）再注入组件点选桥；
 * 令牌无效时该参数同样被忽略。
 *
 * 排在 `PcWapSwitch` 之后：它写入 `activeTemplatePack`，本类需要覆盖它。
 */
final class ThemePreviewResolve
{
    public function __construct(
        private readonly ThemePreviewService $previewService,
        private readonly TemplateListService $templateListService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->get('td_pt');
        $mock  = $request->get('td_member_mock');
        if (is_string($mock) && $mock !== '') {
            $request->themeDesignMemberMock = $mock;
        }
        // ：只有 Page Builder 搭建器画布（PreviewIframeHost）在 URL 上带 `td_pb_edit=1`；向导实时预览、新标签页打开都是只读。
        // 只认 URL、不写 Cookie：同源的向导 iframe 不能继承编辑模式。
        $pbEdit = $request->get('td_pb_edit') === '1';
        $theme  = $this->resolvePreviewTheme($request);
        $this->stripThemeDesignQuery($request);

        if ($theme === null) {
            return $next($request);
        }

        $request->themeDesignPreview = $theme;
        $request->activeTemplatePack = $theme;
        if (is_string($token) && $token !== '') {
            $request->themeDesignPreviewToken = $token;
        }

        /** @var Response $response */
        $response = $next($request);
        if (str_contains(strtolower((string) $response->getHeader('Content-Type')), 'text/html')) {
            $html = PreviewLinkScript::inject((string) $response->getContent(), $theme, is_string($token) ? $token : '');
            if ($pbEdit) {
                $html = PageBuilderPreviewBridge::injectIntoLayout($html);
            }
            $response->content($html);
        }

        $response = $response->header([
            'Cache-Control' => 'no-store',
            'X-Robots-Tag'  => 'noindex, nofollow',
        ]);

        if (!is_string($token) || $token === '') {
            return $response;
        }

        $cookie = [
            'path'     => '/',
            'samesite' => 'Lax',
            'httponly' => true,
            'expire'   => 7200,
        ];

        return $response
            ->cookie('td_preview', '1', $cookie)
            ->cookie('td_theme', $theme, $cookie)
            ->cookie('td_pt', $token, $cookie);
    }

    private function resolvePreviewTheme(Request $request): ?string
    {
        $flag  = $request->get('td_preview');
        $theme = $request->get('td_theme');
        $token = $request->get('td_pt');

        if (!is_string($flag) || $flag === '' || $flag === '0' || !is_string($theme) || !is_string($token)) {
            return null;
        }

        if (!TemplateListService::isValidName($theme)) {
            return null;
        }

        if (!$this->previewService->verify($token, $theme)) {
            return null;
        }

        return $this->templateListService->exists($theme) ? $theme : null;
    }

    /**
     * 预览令牌写入 Cookie 后，控制器与 PublicService 仍读 `$request->get()`；
     * `td_*` 不在各列表白名单内会触发 422，须在进入路由前剥离。
     */
    private function stripThemeDesignQuery(Request $request): void
    {
        $get = $request->get();
        foreach (['td_preview', 'td_theme', 'td_pt', 'td_member_mock', 'td_pb_edit', '_td'] as $key) {
            unset($get[$key]);
        }

        $request->withGet($get);
    }
}
