<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\model\User;
use app\common\service\UserAuthService;
use app\Request;
use think\Response;

/**
 * 会员页登录态 Cookie（原裁定清单第 15 条，作者裁定「会员中心整页登录态照 v10」，
 * 计划 ）。
 *
 * v10 的会员登录态是 Cookie，会员页可以在地址栏直接打开/刷新/从外链进入；
 * v11 的 token 默认只走 `Authorization: Bearer`，浏览器地址栏导航带不上这个
 * 头。本类承载"额外下发的 Cookie"：值与 Bearer 是**同一个 token、同一份 Valkey
 * 记录**（`UserAuthService::issueToken()`），因此 logout、改密/封禁触发的
 * `invalidateAllTokens()` 对它同样立即生效，不存在第二套会话。
 *
 * **只供页面渲染**：只有 `UserAuthService::resolvePageUser()`（`MemberPageGuard`
 * 与登录/注册页的"已登录则跳转"）会读它；`/api/*` 的 `UserAuth` 中间件与
 * `resolveRequestUser()` 不读，所有写操作仍然要求 Bearer，CSRF 面不扩大
 * （见  §3.4a）。
 *
 * 属性：HttpOnly、SameSite=Lax、Path=/、Secure 随请求协议、有效期与 token 一致。
 */
final class MemberPageCookie
{
    public const NAME = 'cmsai_user_token';

    /** 主题 JS 读写的登录 token Cookie 名（见 {@see self::issueScriptToken()}）。 */
    public const SCRIPT_NAME = 'mac_user_token';

    /**
     * 登录/注册/社交登录成功后把 token 写进响应的 Set-Cookie。
     */
    public static function issue(Response $response, Request $request, string $token, int $expiresIn): Response
    {
        return $response->cookie(self::NAME, $token, self::options($request, $expiresIn));
    }

    /**
     * 主题 JS 的登录态 Cookie（`public/theme/default/js/mac-user-auth.js` 的 `mac_user_token`），名称与属性同该脚本
     * `setToken()` → `cookieSet()`：`path=/`、`SameSite=Lax`、https 时 `Secure`、**非** HttpOnly（脚本要读它带 Bearer）。
     * 只在第三方登录回调整页跳转时由服务端代写：那条路径上没有脚本去调 `saveLoginResult()`，不写的话
     * 会员页能识别登录态、前台脚本却认为未登录。值与 Bearer 是同一个 token，不新增会话。
     */
    public static function issueScriptToken(Response $response, Request $request, string $token, int $expiresIn): Response
    {
        return $response->cookie(self::SCRIPT_NAME, $token, ['httponly' => false] + self::options($request, $expiresIn));
    }

    /**
     * 回写一枚立即过期的同名 Cookie（登出用）。
     */
    public static function clear(Response $response, Request $request): Response
    {
        return $response->cookie(self::NAME, '', self::options($request, -3600));
    }

    /**
     * 回写一枚立即过期的脚本可读 Cookie（`mac_user_token`，登出用）。
     */
    public static function clearScriptToken(Response $response, Request $request): Response
    {
        return $response->cookie(self::SCRIPT_NAME, '', ['httponly' => false] + self::options($request, -3600));
    }

    /**
     * 请求里携带的 Cookie token；形状不是 64 位十六进制（`issueToken()` 的产物）
     * 一律当作没有，不把任意客户端输入送去做 Valkey 查找。
     */
    /** 与 {@see UserAuthService::issueToken()} 的 TTL 一致，补发脚本 Cookie 时用全量窗口。 */
    public const TOKEN_TTL = 7200;

    /**
     * 登录/注册/社交登录成功时下发 HttpOnly + 脚本可读两枚 Cookie（值相同）。
     */
    public static function attachV11Tokens(Response $response, Request $request, string $token, int $expiresIn): Response
    {
        return self::issueScriptToken(
            self::issue($response, $request, $token, $expiresIn),
            $request,
            $token,
            $expiresIn,
        );
    }

    /**
     * 会员中心 GET 响应：保证 `mac-user-auth.js` 能读到 Bearer（ PB 走
     * `login_or_register` 时原先只签 v10 Cookie，页面像已登录但 `/api/user/portrait`
     * 等写接口 401）。已有页面 Cookie 但缺脚本 Cookie 时只补 `mac_user_token`；
     * 仅 legacy v10 Cookie 时签发一枚新的 v11 token 并种两枚 Cookie。
     */
    public static function ensureJsReadableTokenOnMemberPage(
        Response $response,
        Request $request,
        User $user,
        UserAuthService $authService,
    ): Response {
        if ($user->id < 1) {
            return $response;
        }

        $pageToken = self::token($request);
        if ($pageToken !== null) {
            $scriptRaw = $request->cookie(self::SCRIPT_NAME);
            if (is_string($scriptRaw) && hash_equals($pageToken, $scriptRaw)) {
                return $response;
            }

            return self::issueScriptToken($response, $request, $pageToken, self::TOKEN_TTL);
        }

        if (UserAuthService::bearerToken($request) !== null) {
            return $response;
        }

        $issued = $authService->issueTokenForMemberPageBridge($user);

        return self::attachV11Tokens($response, $request, $issued['token'], (int) $issued['expires_in']);
    }

    public static function token(Request $request): ?string
    {
        // HttpOnly 页 Cookie 优先；缺失时回落同值的脚本可读 Cookie（mac_user_token）。
        // 主题登录成功后两枚都会写，但共享页缓存 / 仅补 Bearer 的路径常只剩后者——
        // /ai-chat/:id 等页渲染也要能认出主人，否则侧栏有会话、正文却是「已结束」。
        $raw = $request->cookie(self::NAME);
        if (!is_string($raw) || preg_match('/^[0-9a-f]{64}$/', $raw) !== 1) {
            $raw = $request->cookie(self::SCRIPT_NAME);
        }

        if (!is_string($raw) || preg_match('/^[0-9a-f]{64}$/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    /**
     * @return array{expire: int, path: string, secure: bool, httponly: bool, samesite: string}
     */
    private static function options(Request $request, int $expire): array
    {
        return [
            'expire'   => $expire,
            'path'     => '/',
            'secure'   => $request->isSsl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }
}
