<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\task\TaskService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 前台任务（docs/contracts/api-points.md「任务」一节，阶段 11「会员变现」
 * 计划任务包 11B「签到 + 任务 + 里程碑」）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`）。**没有任何上报进度的接口**——进度由
 * `app\common\service\task\TaskProgressService` 在对应行为发生时服务端
 * 自增（计划「v11 取舍」第 11 条），客户端只能查询、领取，不能上报。
 */
final class Task extends BaseController
{
    public function __construct(App $app, private readonly TaskService $taskService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /api/tasks`：启用中的任务 + 当前用户本期进度。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        if ($query !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $items = $this->taskService->listForUser($this->authUser()->id);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /**
     * `POST /api/tasks/{id}/claim`：领取任务奖励，未达标 422
     * `task_not_ready`，重复领取幂等返回既有结果（`already_claimed=true`）。
     */
    public function claim(int $id): Response
    {
        $result = $this->taskService->claim($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
