<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\Request;
use think\exception\ValidateException;
use think\Response;

/**
 * 第三方登录回调被浏览器整页打开时的出参。
 * 原生 `GET /api/oauth/{provider}/callback` 的浏览器分支与 v10 旧入口 `index.php/user/logincallback`共用。
 */
final class OAuthCallbackRedirect
{
    /**
     * @param callable(): array{status: string, created: bool, token: string, expires_in: int} $runCallback
     */
    public static function respond(Request $request, callable $runCallback): Response
    {
        try {
            $result = $runCallback();
        } catch (ApiException $e) {
            return self::toLogin($e->code()->value);
        } catch (ValidateException) {
            return self::toLogin(ErrorCode::ValidationFailed->value);
        }

        // 已登录改绑：沿用当前登录态，不换 token。
        if ($result['status'] === 'bound') {
            return redirect('/user/index');
        }

        $token     = $result['token'];
        $expiresIn = $result['expires_in'];

        return MemberPageCookie::issueScriptToken(
            MemberPageCookie::issue(redirect('/user/index'), $request, $token, $expiresIn),
            $request,
            $token,
            $expiresIn,
        );
    }

    public static function toLogin(string $errorCode): Response
    {
        return redirect('/user/login?oauth_error=' . $errorCode);
    }
}
