<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\oauth\OAuthBindingService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 会员第三方登录绑定管理（阶段 13「系统设置与外部整合」计划任务包 13D
 * 「社交登录」，docs/contracts/openapi.yaml api-user-oauth-binding 标签）。
 * 全部端点需要登录（路由层挂 `app\api\middleware\UserAuth`），只做
 * 「校验形状 → 调用 Service → 出参」，业务规则均在
 * `app\common\service\oauth\OAuthBindingService`。
 */
final class UserOAuth extends BaseController
{
    public function __construct(App $app, private readonly OAuthBindingService $bindingService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $items = $this->bindingService->list($this->authUser());

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function create(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, [
            'provider' => 'require|string',
            'code'     => 'require|string',
            'state'    => 'require|string',
        ]);

        $result = $this->bindingService->bind(
            $this->authUser(),
            (string) $data['provider'],
            (string) $data['code'],
            (string) $data['state'],
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function delete(int $id): Response
    {
        $this->bindingService->unbind($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `Auth::me()`/`UserRecord::authUser()` 的既有取法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
