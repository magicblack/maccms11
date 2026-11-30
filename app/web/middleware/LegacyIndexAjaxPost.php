<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\service\legacyapi\LegacyIndexAjaxService;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\seo\LegacyIndexLinkResolver;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\service\user\LegacyUserService;
use app\common\util\LegacyApiEnvelope;
use app\common\util\LegacyPathinfo;
use app\Request;
use Closure;
use think\Response;

/**
 * v10 前台小接口的 POST 认领：v10 默认模板 `home.js` 用 POST 调 `index.php/ajax/score`（`:253,262,292`）、
 * `index.php/user/login`（`:668`）、`index.php/user/logout`（`:678`）。`Route::miss()` 只接 GET（GET 的同一批地址由
 * `UrlRuleDispatch` 兜底链转给 {@see LegacyIndexAjaxService}），POST 进不去，所以同 {@see LegacyIndexSocial} 用中间件认领。
 *
 * 只认字面量 `index.php/` 前缀（v10 `home.js` 都带它），地址解析同 GET：`ajax/*`、`qrcode/index`、`verify/check` 由
 * {@see LegacyIndexLinkResolver::resolveIndexAjax()} 判定；另认 `user/login`、`user/logout`。
 *
 * 位置：web 中间件栈最后（与 {@see LegacyIndexSocial} 相邻）：IP 限制、关站、模板选择、请求清洗对它同样生效。
 */
final class LegacyIndexAjaxPost
{
    private const LITERAL_PREFIX = 'index.php/';

    public function __construct(
        private readonly LegacyIndexLinkResolver $resolver,
        private readonly LegacyPathinfo $pathinfo,
        private readonly LegacyIndexAjaxService $ajaxService,
        private readonly LegacyUserService $userService,
        private readonly LegacyUserAuthResolver $authResolver,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->isPost()) {
            return $next($request);
        }
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        if (!str_starts_with($path, self::LITERAL_PREFIX)) {
            return $next($request);
        }

        $claimed = $this->resolver->resolveIndexAjax($path);
        if ($claimed !== null) {
            return $this->ajaxService->handle($claimed['controller'], $claimed['action'], $request, $claimed['params']);
        }

        $rest   = $this->pathinfo->stripSuffix(trim(substr($path, strlen(self::LITERAL_PREFIX)), '/'));
        $action = strtolower(str_replace($this->pathinfo->depr(), '/', $rest));

        return match ($action) {
            'user/login' => $this->userService->indexLogin($request),
            // v10 `User::logout()`（`application/index/controller/User.php:321-329` + `common/model/User.php:805-814`）。
            'user/logout' => $this->authResolver->clearLoginCookies(LegacyApiEnvelope::fail(1, LegacyLang::t('model/user/logout_ok'))),
            default       => $next($request),
        };
    }
}
