<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\util\ClientIp;
use app\Request;
use Closure;
use think\Response;

/**
 * 安全响应头与 CSP（阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤
 * 接线」，v10 `application/common/behavior/SecurityHeaders.php`，原挂在
 * `response_send` 类钩子、全入口生效）。
 *
 * 挂在 web、api、admin 三个应用（各自 `middleware.php` 独立一行），
 * `app/openapi` 不挂——`openapi` 应用服务的是第三方开放平台对接方，不是
 * 浏览器渲染的页面/由浏览器发起的跨源请求，`X-Frame-Options`/CSP 这类
 * 浏览器安全头对它没有意义。
 *
 * ## 已有同名响应头不覆盖
 *
 * `$response->header()` 用 `array_merge()` 实现，后写的值会覆盖先写的
 * 同名头（`vendor/topthink/framework/src/think/Response.php`）。本类在
 * `$next()` 之后才追加头，如果不加判断会覆盖控制器已经显式设置的同名头
 * （如 `app\admin\controller\Index` 给 `public/admin/index.html` 设置的
 * `Cache-Control: no-cache`——本类不下发 `Cache-Control`，不会实际冲突，
 * 但"已有同名头不覆盖"是通用防线，不依赖"当前恰好没有交集"这个易变的
 * 事实）。{@see applyIfAbsent()} 逐个头判断 `getHeader()` 是否已有值，
 * 有则跳过。
 *
 * ## HSTS 的 HTTPS 判定
 *
 * 不直接信任 `X-Forwarded-Proto`（`think\Request::isSsl()` 会，但那与本
 * 仓库对 `X-Forwarded-For` 的谨慎口径不一致），改用
 * {@see ClientIp::isHttps()}——只有 `REMOTE_ADDR` 命中
 * `config('app.trusted_proxies')` 时才采信该头，理由同 `ClientIp` 类文档。
 */
final class SecurityHeaders
{
    /**
     * v10 `SecurityHeaders::defaultCspPolicy()`：兼容常见模板，允许内联
     * 脚本/样式、外链图片与播放器 iframe；可按需在后台
     * `security.csp_policy` 覆盖。**指令内容逐条一字不改地照搬 v10**，
     * 但拼接分隔符从 v10 的 `implode(' ', ...)`（纯空格）改成
     * `implode('; ', ...)`——**这是修正 v10 自身的拼接缺陷，不是照搬
     * 对象**：CSP 语法要求指令之间用 `;` 分隔，纯空格拼接会让浏览器把
     * 整串都当成第一个指令（`default-src`）的取值列表解析，后面
     * `object-src 'none'` 等独立指令实际从未生效——v10 这个函数从写出来
     * 就没有真正达成它字面上承诺的多指令策略。阶段 19A 验收返工第 1 项。
     */
    public static function defaultCspPolicy(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' https: http:",
            "style-src 'self' 'unsafe-inline' https: http:",
            "img-src 'self' data: blob: https: http:",
            "font-src 'self' data: https: http:",
            "connect-src 'self' https: http: ws: wss:",
            "media-src 'self' blob: https: http:",
            "frame-src 'self' https: http:",
            "worker-src 'self' blob:",
            "form-action 'self' https: http:",
        ]);
    }

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $security = $this->configService->get('security');

        if ((bool) $security['headers_baseline_enabled']) {
            $baseline = [
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy'        => 'strict-origin-when-cross-origin',
                'X-DNS-Prefetch-Control' => 'off',
            ];
            // 主题设计预览页要嵌进后台 SPA iframe。开发态 admin-ui（如 :9327）与前台
            // （:8099）不同源，`SAMEORIGIN` 会让浏览器整页拒显（空白 iframe）。只认
            // ThemePreviewResolve 校验过 `td_pt` 令牌后写入的 `themeDesignPreview`：URL 上的
            // `td_preview`/`td_theme` 任何人都能拼，不能凭它去掉防点击劫持头（PR #1026 审核 P0）。
            $previewTheme = $request->themeDesignPreview ?? null;
            if (!is_string($previewTheme) || $previewTheme === '') {
                $baseline['X-Frame-Options'] = 'SAMEORIGIN';
            }
            $this->applyIfAbsent($response, $baseline);

            if (ClientIp::isHttps($request)) {
                $this->applyIfAbsent($response, [
                    'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
                ]);
            }
        }

        $this->applyCsp($response, $security);

        return $response;
    }

    /**
     * @param array<string, mixed> $security
     */
    private function applyCsp(Response $response, array $security): void
    {
        $mode = (string) $security['csp_mode'];
        if ($mode === 'off') {
            return;
        }

        $policy = trim((string) $security['csp_policy']);
        if ($policy === '') {
            $policy = self::defaultCspPolicy();
        }

        $reportUri = trim((string) $security['csp_report_uri']);
        if ($reportUri !== '') {
            // 同 v10：策略末尾已有分号则只补空格，否则补 "; "，避免
            // "...none;;report-uri ..." 这类双分号。
            $policy .= (str_ends_with(rtrim($policy), ';') ? ' ' : '; ') . 'report-uri ' . $reportUri;
        }

        $headerName = $mode === 'report_only' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
        $this->applyIfAbsent($response, [$headerName => $policy]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function applyIfAbsent(Response $response, array $headers): void
    {
        foreach ($headers as $name => $value) {
            if ($response->getHeader($name) === null) {
                $response->header([$name => $value]);
            }
        }
    }
}
