<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\util\LegacyPathinfo;
use app\Request;
use app\web\controller\LegacyIndexSocial as SocialController;
use Closure;
use think\App;
use think\Response;

/**
 * v10 前台评论、留言板旧接口的认领：`index.php/comment/{ajax,saveData,report,digg}`、
 * `index.php/gbook/{ajax,report,saveData}`，以及 POST 的 `index.php/comment/index`、`index.php/gbook/index`
 * （v10 `index()` 遇 POST 直接 `return $this->saveData()`）。v10 默认模板的 `home.js` 与基于它的第三方模板都打这些地址。
 *
 * 为什么是中间件：`Route::miss()` 只接 GET（GET 的旧链接由 `UrlRuleDispatch` → `LegacyIndexLinkResolver` 处理），POST
 * 进不去；这些动作 v10 也不限方法。GET 的 `comment/index`、`gbook/index` 不认领，仍由旧链接解析 301 到 `/comment`、`/gbook`。
 *
 * 解析同 {@see LegacyIndexPaymentNotify}：按原始 URI（两种运行时 `pathinfo()` 不同），前缀是字面量 `index.php/`；剥 URL
 * 后缀，`legacy.pathinfo_depr` 与 `/` 都当分隔符；控制器、动作转小写（v10 `url_convert`）；其后的分段两两配对成参数，与查询串、
 * 表单合并，路径参数优先。
 *
 * 位置：web 中间件栈最后（`XssInputFilter` 之后）——v10 的 IP 限制、关站、内置浏览器引导、请求清洗对这些动作同样生效，
 * 模板选择（`PcWapSwitch`、`ThemePreviewResolve`）也与前台页面一致。
 */
final class LegacyIndexSocial
{
    private const LITERAL_PREFIX = 'index.php/';

    /** 控制器 => 任何方法都认领的动作。 */
    private const ACTIONS = [
        'comment' => ['ajax', 'savedata', 'report', 'digg'],
        'gbook'   => ['ajax', 'savedata', 'report'],
    ];

    public function __construct(
        private readonly App $app,
        private readonly LegacyPathinfo $pathinfo,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        if (!str_starts_with($path, self::LITERAL_PREFIX)) {
            return $next($request);
        }

        $segments = $this->segments(substr($path, strlen(self::LITERAL_PREFIX)));
        if (count($segments) < 2) {
            return $next($request);
        }
        $controller = strtolower($segments[0]);
        $action     = strtolower($segments[1]);
        if (!isset(self::ACTIONS[$controller])
            || !(in_array($action, self::ACTIONS[$controller], true) || ($action === 'index' && $request->isPost()))) {
            return $next($request);
        }

        $pairs = $this->pathinfo->pairs(array_slice($segments, 2));
        if ($pairs !== []) {
            $merged  = array_merge((array) $request->get(), (array) $request->post(), $pairs);
            $request = $request->withGet($merged)->withPost($merged);
        }

        return $this->app->make(SocialController::class)->dispatch($controller, $action);
    }

    /**
     * @return array<int, string>
     */
    private function segments(string $rest): array
    {
        $depr = $this->pathinfo->depr();
        $rest = $this->pathinfo->stripSuffix(trim($rest, '/' . $depr));
        $rest = trim(str_replace($depr, '/', $rest), '/');

        return $rest === '' ? [] : explode('/', $rest);
    }
}
