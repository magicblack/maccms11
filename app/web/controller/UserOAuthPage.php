<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\oauth\OAuthLoginService;
use app\common\service\UserAuthService;
use app\common\util\ClientIp;
use app\common\util\OAuthCallbackRedirect;
use think\App;
use think\Response;

/**
 * v10 第三方登录的两个浏览器入口：
 * `index.php/user/oauth?type=<provider>` 302 到授权地址，`index.php/user/logincallback/type/<provider>` 是授权地址里的回调
 * （`OAuthRedirectUri`）。两者都交给原生 `/api/oauth/*` 背后的同一个 `OAuthLoginService`，不另写一套。
 */
final class UserOAuthPage extends BaseController
{
    public function __construct(
        App $app,
        private readonly OAuthLoginService $loginService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function oauth(): Response
    {
        try {
            $result = $this->loginService->authorize($this->provider());
        } catch (ApiException $e) {
            return OAuthCallbackRedirect::toLogin($e->code()->value);
        }

        return redirect($result['authorize_url']);
    }

    /**
     * 已登录时把当前会员交给 `callback()` 走 v10 改绑（见该方法文档）。
     */
    public function loginCallback(): Response
    {
        return OAuthCallbackRedirect::respond($this->request, function (): array {
            $query = $this->request->get();
            $this->validate($query, [
                'code'  => 'require|string',
                'state' => 'require|string',
            ]);

            return $this->loginService->callback(
                $this->provider(),
                (string) $query['code'],
                (string) $query['state'],
                ClientIp::resolve($this->request),
                $this->userAuthService->resolvePageUser($this->request),
            );
        });
    }

    /** 路由段 `type/<provider>` 或查询参数 `?type=`（v10 两种写法都有）。 */
    private function provider(): string
    {
        $type = $this->request->route('type') ?? $this->request->get('type', '');

        return is_string($type) ? strtolower(trim($type)) : '';
    }
}
