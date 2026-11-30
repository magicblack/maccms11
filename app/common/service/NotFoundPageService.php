<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\util\StatusPageText;
use app\common\util\ThemeRenderer;
use think\App;
use think\exception\HttpException;
use think\exception\RouteNotFoundException;
use think\Request;
use think\Response;
use Throwable;

/**
 * v10 `app.page_404`（v11 `template.page_404`）自定义 404 页，照 `application/common/controller/All.php:214-231`
 * `page_error()`：详情类页面取不到内容时，用当前主题的 `public/<page_404>` 模板（为空用 `jump`）出 404 页，模板变量 `url`
 * （AJAX 请求为空串，否则 `javascript:history.back(-1);`）、`wait`（3）、`msg`/`title`。
 *
 * 只接前台 `web` 应用里控制器主动抛的 404（`abort(404)`）；路由未命中（`RouteNotFoundException`）在 v10 也不走这个模板。
 * 主题没有该模板、或渲染出错时返回 null，调用方回落前台状态页（{@see StatusPageService}，；路由未命中同样走它，
 *  的 2 秒自动跳回首页按 #1500 去掉，改为页面上的「返回首页」按钮）。
 */
final class NotFoundPageService
{
    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
    ) {
    }

    public function render(Request $request, Throwable $e): ?Response
    {
        if (!$e instanceof HttpException || $e instanceof RouteNotFoundException || $e->getStatusCode() !== 404) {
            return null;
        }

        $page = trim((string) $this->configService->get('template')['page_404']);
        $page = $page === '' ? 'jump' : $page;
        // 写入时已按 pattern 校验；这里再挡一次，模板名拼进路径。
        if (preg_match('/\A[A-Za-z0-9_-]{1,60}\z/', $page) !== 1) {
            return null;
        }
        $template = 'public/' . $page;
        // ：片段接口（`ajax_detail` 等）取不到内容时 v10 同样走 `page_error()` 出这张 404 页；清掉片段模板标记，
        // 否则 `ThemeRenderer::render()` 会把 404 模板换成 `<模块>/ajax_*`。
        /** @var \app\Request $appRequest */
        $appRequest               = $this->app->request;
        $appRequest->ajaxTemplate = null;

        try {
            if (!ThemeRenderer::templateExists($this->app, $template)) {
                return null;
            }

            $kCfg = ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
            try {
                $kCfg = app(KanjuThemeConfig::class)->bag();
            } catch (\Throwable) {
                // 插件未就绪时广告位走本地 placeholder
            }

            // ：详情控制器不切进程语言，带语言前缀的 404 按 URL 的语言出文案（模板渲染也在该语言下，`lang()` 一致）。
            // ：标题/主句统一 `web.page_not_found`（「页面不存在」类），不再用异常消息或 `web.page_404_msg`（「获取失败」）。
            return StatusPageText::inLang($this->app->lang, $this->pathLang($request), function () use ($request, $template, $kCfg): Response {
                $notFound = (string) lang('web.page_not_found');

                return ThemeRenderer::render($this->app, $template, [
                    'url'   => $request->isAjax() ? '' : 'javascript:history.back(-1);',
                    'wait'  => 3,
                    'msg'   => $notFound,
                    'title' => $notFound,
                    // ：原生主题 `public/404`、`public/jump` 的固定文案（九语）与页面语言。
                    'texts' => StatusPageText::texts(),
                    'lang'  => $this->app->lang->getLangSet(),
                    'k_cfg' => $kCfg,
                ], true)->code(404);
            });
        } catch (Throwable) {
            return null;
        }
    }

    private function pathLang(Request $request): ?string
    {
        return StatusPageText::pathLang($request->pathinfo(), (array) $this->configService->get('lang')['enabled']);
    }
}
