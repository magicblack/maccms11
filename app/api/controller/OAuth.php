<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\oauth\OAuthLoginService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\util\MemberPageCookie;
use app\common\util\OAuthCallbackRedirect;
use think\App;
use think\Response;

/**
 * 社交登录：发起授权 + 回调（阶段 13「系统设置与外部整合」计划任务包
 * 13D「社交登录」，docs/contracts/openapi.yaml api-oauth 标签）。两个
 * 端点均无需登录——`authorize()` 匿名可用（登录后绑定走
 * `app\api\controller\UserOAuth::bind()`，不复用本控制器），`callback()`
 * 是第三方浏览器重定向回来的落地点，天然不带我们的 Authorization 头。
 * 只做「校验形状 → 调用 Service → 出参」，业务逻辑全部在
 * `app\common\service\oauth\OAuthLoginService`。
 */
final class OAuth extends BaseController
{
    public function __construct(App $app, private readonly OAuthLoginService $loginService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /api/oauth/providers`：当前对前台可见的第三方登录方式，不含任何凭据。
     */
    public function providers(): Response
    {
        return ApiResponse::ok(['providers' => $this->loginService->availableProviders()], (string) $this->request->traceId);
    }

    public function authorize(string $provider): Response
    {
        $result = $this->loginService->authorize($provider);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 浏览器整页导航（第三方把浏览器重定向回来）时照 v10 `User::logincallback()`（`User.php:406`
     * `redirect('user/index')`，失败 `error()`）返回 302，见 {@see self::isBrowserNavigation()}；
     * 其它调用方维持 JSON 契约。
     */
    public function callback(string $provider): Response
    {
        if (!$this->isBrowserNavigation()) {
            $result = $this->runCallback($provider);

            return MemberPageCookie::issue(ApiResponse::ok($result, (string) $this->request->traceId), $this->request, (string) $result['token'], (int) $result['expires_in']);
        }

        return OAuthCallbackRedirect::respond($this->request, fn (): array => $this->runCallback($provider));
    }

    /**
     * @return array{status: string, created: bool, token: string, expires_in: int}
     */
    private function runCallback(string $provider): array
    {
        $query = $this->request->get();
        $this->validate($query, [
            'code'  => 'require|string',
            'state' => 'require|string',
        ]);

        return $this->loginService->callback(
            $provider,
            (string) $query['code'],
            (string) $query['state'],
            ClientIp::resolve($this->request),
        );
    }

    /**
     * 浏览器地址栏/重定向导航都带 `Accept: text/html,...`；`fetch`/XHR 默认是任意类型通配或显式 `application/json`，
     * 带 `X-Requested-With` 的也一律按接口调用处理。
     */
    private function isBrowserNavigation(): bool
    {
        $accept = $this->request->header('accept', '');
        $xhr    = $this->request->header('x-requested-with', '');

        return is_string($accept) && str_contains(strtolower($accept), 'text/html') && ($xhr === '' || $xhr === null);
    }
}
