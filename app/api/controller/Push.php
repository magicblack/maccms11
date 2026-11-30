<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\user\LegacyUserService;
use app\common\service\UserAuthService;
use app\common\service\webpush\PushSubscriptionService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\PushSubscribeValidate;
use app\common\validate\PushUnsubscribeValidate;
use think\App;
use think\Response;

/**
 * Web Push 浏览器订阅（docs/contracts/openapi.yaml api-push 标签，阶段 10
 * 「通知体系」计划任务包 10D）。不挂 `UserAuth` 中间件——游客也可以订阅
 * 站点级推送（`user_id=0`，同 `notify.user_id=0`「0 是合法值」的既有
 * 口径），登录态是可选的，只是用来把订阅归到具体会员名下。只做「校验
 * 形状 → 调用 Service → 出参」，业务逻辑全部在
 * `app\common\service\webpush\PushSubscriptionService`。
 */
final class Push extends BaseController
{
    public function __construct(
        App $app,
        private readonly PushSubscriptionService $subscriptionService,
        private readonly UserAuthService $userAuthService,
        private readonly LegacyUserService $legacyUserService,
    ) {
        parent::__construct($app);
    }

    public function subscribe(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, PushSubscribeValidate::class);

        $user = $this->userAuthService->resolveRequestUser($this->request);

        $userAgentHeader = $this->request->header('User-Agent', '');

        $this->subscriptionService->subscribe(
            $user !== null ? $user->id : 0,
            (string) $data['endpoint'],
            (string) $data['p256dh'],
            (string) $data['auth'],
            is_string($userAgentHeader) ? $userAgentHeader : '',
            ClientIp::resolve($this->request),
        );

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function unsubscribe(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, PushUnsubscribeValidate::class);

        $user = $this->userAuthService->resolveRequestUser($this->request);

        $this->subscriptionService->unsubscribe($user !== null ? $user->id : 0, (string) $data['endpoint']);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function vapid(): Response
    {
        return ApiResponse::ok($this->legacyUserService->vapidPublicPayload(), (string) $this->request->traceId);
    }
}
