<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\sign\SignInService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 前台签到（docs/contracts/api-points.md「签到」一节，阶段 11「会员变现」
 * 计划任务包 11B「签到 + 任务 + 里程碑」）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\sign\SignInService`。
 */
final class Sign extends BaseController
{
    public function __construct(App $app, private readonly SignInService $signInService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /api/sign/checkin`：每日签到，同一天第二次调用返回 422
     * `sign_already_signed`。
     */
    public function checkin(): Response
    {
        $result = $this->signInService->checkin($this->authUser()->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /api/sign/info`：签到状态、当前连签天数、本月签到日历、里程碑
     * 领取状态。
     */
    public function info(): Response
    {
        $query = $this->request->get();
        if ($query !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->signInService->info($this->authUser()->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /api/sign/milestones/{id}/claim`：领取连签里程碑奖励，重复
     * 领取幂等返回既有结果（`already_claimed=true`），不重复发放。
     */
    public function claimMilestone(int $id): Response
    {
        $result = $this->signInService->claimMilestone($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `UserPoints::authUser()` 的既有取法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
