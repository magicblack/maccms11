<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\social\PmService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\PmListValidate;
use app\common\validate\PmSendValidate;
use app\common\validate\PmSettingsValidate;
use think\App;
use think\Response;

/**
 * 前台私信（docs/contracts/openapi.yaml api-pm 标签，阶段 9「互动与社交」
 * 计划任务包 9E）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\social\PmService`。
 */
final class Pm extends BaseController
{
    public function __construct(App $app, private readonly PmService $pmService)
    {
        parent::__construct($app);
    }

    public function send(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, PmSendValidate::class);

        if (array_diff_key($data, ['to_uid' => true, 'content' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ip     = ClientIp::resolve($this->request);
        $result = $this->pmService->send($this->authUser(), (int) $data['to_uid'], (string) $data['content'], $ip);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function conversations(): Response
    {
        $query = $this->request->get();
        $this->validate($query, PmListValidate::class);

        $result = $this->pmService->conversations($this->authUser(), $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function conversationMessages(int $peerId): Response
    {
        $query = $this->request->get();
        $this->validate($query, PmListValidate::class);

        $result = $this->pmService->messages($this->authUser(), $peerId, $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function unreadCount(): Response
    {
        return ApiResponse::ok(['unread' => $this->pmService->unreadCount($this->authUser())], (string) $this->request->traceId);
    }

    public function markRead(int $peerId): Response
    {
        $count = $this->pmService->markRead($this->authUser(), $peerId);

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function deleteConversation(int $peerId): Response
    {
        $this->pmService->deleteConversation($this->authUser(), $peerId);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function block(int $id): Response
    {
        $this->pmService->block($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function unblock(int $id): Response
    {
        $this->pmService->unblock($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function listBlocks(): Response
    {
        $query = $this->request->get();
        $this->validate($query, PmListValidate::class);

        $result = $this->pmService->listBlocks($this->authUser(), $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function updateSettings(): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, PmSettingsValidate::class);

        if (array_diff_key($data, ['allow_stranger' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $allowStranger = filter_var($data['allow_stranger'], FILTER_VALIDATE_BOOLEAN);
        $result        = $this->pmService->updateSettings($this->authUser(), $allowStranger);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function getSettings(): Response
    {
        $result = $this->pmService->getSettings($this->authUser());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `UserRecord::authUser()` 既定写法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
