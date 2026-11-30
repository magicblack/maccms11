<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\model\User;
use app\common\service\UserAuthService;
use app\common\util\MemberPageCookie;
use app\Request;
use Closure;
use think\facade\Log;
use think\Response;

/**
 * 前台页面浏览的会员登录态：浏览器整页导航只带页面 Cookie（`MemberPageCookie`，与 Bearer 同一个 token），
 * 不带 `Authorization`。内容页（播放、下载、阅读、详情、列表）此前只认 Bearer，会员买了内容后整页刷新仍按游客渲染、门闸还在。
 *
 * 本中间件只对 GET/HEAD、且请求没带 Bearer 头时，用 {@see UserAuthService::resolvePageUser()} 解析一次，把结果写进
 * `authUser`/`authResolved`——之后 `resolveRequestUser()`、`ClientIdentity::resolve()`、`PopedomFilterResolve` 与各控制器
 * 读到的都是这个会员（v10 前台页面同样按 Cookie 识别会员）。写请求（POST 等）不在这里放行 Cookie：它们照旧只认 Bearer，
 * 或在各自入口经 `resolvePageUser()` + CSRF 校验（如 `index.php/user/ajax_*`），不扩大 CSRF 面。
 *
 * 解析失败（Valkey 不可用等）只记日志、不改请求状态，按原来的游客路径继续，不让页面因此 500。
 */
final class PageUserResolve
{
    public function __construct(private readonly UserAuthService $userAuthService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->authResolved && in_array($request->method(), ['GET', 'HEAD'], true) && UserAuthService::bearerToken($request) === null) {
            try {
                $request->authUser     = $this->userAuthService->resolvePageUser($request);
                $request->authResolved = true;
            } catch (\Throwable $e) {
                Log::record('PageUserResolve 解析页面 Cookie 登录态失败，按游客继续：' . $e->getMessage(), 'warning');
            }
        }

        $response = $next($request);

        // 只给正常渲染出来的会员页（200）补 token。跳转/错误响应不补：`GET /user/logout` 是 302，登录态是在控制器之前
        // 按请求里的 v10 Cookie 解析出来的，这里再签一枚新 token 会把刚登出的会员原样登回去。
        $user = $request->authUser;
        if ($user instanceof User && $user->id > 0 && $response->getCode() === 200 && self::shouldSyncMemberPageApiToken($request)) {
            try {
                $response = MemberPageCookie::ensureJsReadableTokenOnMemberPage(
                    $response,
                    $request,
                    $user,
                    $this->userAuthService,
                );
            } catch (\Throwable $e) {
                Log::record('PageUserResolve 补发会员页 mac_user_token 失败，按原响应继续：' . $e->getMessage(), 'warning');
            }
        }

        return $response;
    }

    /** 会员中心可读页（非登录/注册表单页）才补 Bearer Cookie，避免游客页误签发。 */
    private static function shouldSyncMemberPageApiToken(Request $request): bool
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return false;
        }

        $path = ltrim(str_replace('\\', '/', (string) $request->pathinfo()), '/');
        if ($path === 'user') {
            return true;
        }

        if (!str_starts_with($path, 'user/')) {
            return false;
        }

        return !preg_match('#^user/(login|reg|findpass|ajax_login)(/|$)#', $path);
    }
}
