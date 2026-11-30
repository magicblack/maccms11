<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\notify\NotifyService;
use app\common\util\ApiResponse;
use app\common\validate\NotifyListValidate;
use think\App;
use think\Response;

/**
 * 前台站内通知（docs/contracts/openapi.yaml api-notify 标签，阶段 10「通知
 * 体系」计划任务包 10A）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则全部在 `app\common\service\notify\NotifyService`。
 */
final class Notification extends BaseController
{
    public function __construct(App $app, private readonly NotifyService $notifyService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, NotifyListValidate::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true, 'unread' => true, 'type' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->notifyService->list($this->authUser(), $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function unreadCount(): Response
    {
        $count = $this->notifyService->unreadCount($this->authUser());

        return ApiResponse::ok(['unread' => $count], (string) $this->request->traceId);
    }

    public function read(int $id): Response
    {
        $this->notifyService->markRead($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function readAll(): Response
    {
        $this->notifyService->markAllRead($this->authUser());

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `UserRecord::authUser()` 的既有取法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
