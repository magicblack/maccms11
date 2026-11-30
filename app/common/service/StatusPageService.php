<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\StatusPage;
use app\common\util\StatusPageText;
use app\common\util\ThemeRenderer;
use app\common\util\TraceId;
use think\App;
use think\exception\HttpException;
use think\Request;
use think\Response;
use Throwable;

/**
 * 前台错误状态页：`ExceptionHandle` 对 web 应用的路由未命中、以及非调试模式下
 * 主题 404 不接手的其它异常，都由这里出页面。状态码与 `Retry-After` 等头原样保留，不缓存。
 *
 * 当前主题有 `public/error.twig` 时用主题渲染（模板变量：`status`、`kind`〔not_found/error/busy/forbidden/bad〕、`title`、`tip`、
 * `retry_after`〔秒，没有为 null〕、`texts`〔{@see StatusPage::texts()} 的全部文案〕、`trace_id`、`lang`），否则用内建页 {@see StatusPage::html()}。
 * 任何一步抛异常（主题模板出错、库或 Valkey 不可用）都回落零依赖的 {@see StatusPage::fallback()}——500 本身可能就来自这些故障。
 */
final class StatusPageService
{
    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
    ) {
    }

    public function forException(Request $request, Throwable $e): Response
    {
        return $e instanceof HttpException
            ? $this->render($request, $e->getStatusCode(), $e->getHeaders())
            : $this->render($request, 500);
    }

    /** @param array<string, mixed> $headers */
    public function render(Request $request, int $status, array $headers = []): Response
    {
        $traceId    = self::traceId($request);
        $headers    = array_map('strval', array_filter($headers, 'is_scalar'));
        $retryAfter = isset($headers['Retry-After']) && ctype_digit($headers['Retry-After']) ? (int) $headers['Retry-After'] : null;

        try {
            $langSet = StatusPageText::pathLang($request->pathinfo(), (array) $this->configService->get('lang')['enabled']);

            return StatusPageText::inLang($this->app->lang, $langSet, function () use ($status, $traceId, $retryAfter, $headers): Response {
                $theme = $this->themePage($status, $traceId, $retryAfter);
                if ($theme !== null) {
                    return $theme->code($status)->header(array_merge($headers, ['Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache']));
                }

                $siteName = (string) $this->configService->get('site')['name'];

                return StatusPage::response($status, StatusPage::html($status, $traceId, $this->app->lang->getLangSet(), $siteName, $retryAfter), $headers);
            });
        } catch (Throwable) {
            return StatusPage::response($status, StatusPage::fallback($status, $traceId, $request->pathinfo(), $retryAfter), $headers);
        }
    }

    public static function traceId(Request $request): string
    {
        return ($request instanceof \app\Request ? $request->traceId : null) ?? TraceId::generate();
    }

    private function themePage(int $status, string $traceId, ?int $retryAfter): ?Response
    {
        if (!ThemeRenderer::templateExists($this->app, 'public/error')) {
            return null;
        }

        // 同 NotFoundPageService：片段接口出错时不要被换成 `<模块>/ajax_*` 模板。
        /** @var \app\Request $appRequest */
        $appRequest               = $this->app->request;
        $appRequest->ajaxTemplate = null;

        $kind  = StatusPage::kind($status);
        $texts = StatusPage::texts($kind, static fn (string $key, array $vars): string => (string) lang($key, $vars), $retryAfter);

        return ThemeRenderer::render($this->app, 'public/error', [
            'status'      => $status,
            'kind'        => $kind,
            'title'       => $texts['title'],
            'tip'         => $texts['tip'],
            'retry_after' => $retryAfter,
            'texts'       => $texts,
            'trace_id'    => $traceId,
            'lang'        => $this->app->lang->getLangSet(),
        ], true);
    }
}
