<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\UserInviteService;
use app\common\util\ApiResponse;
use app\common\validate\UserInviteeListValidate;
use think\App;
use think\Response;

/**
 * 前台会员「邀请关系」（docs/contracts/openapi.yaml api-user-invite 标签，
 * 阶段 7 计划任务包 7D「邀请关系与用户画像」）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\UserInviteService`。
 */
final class UserInvite extends BaseController
{
    public function __construct(App $app, private readonly UserInviteService $userInviteService)
    {
        parent::__construct($app);
    }

    /**
     * 幂等：已有邀请码直接返回，否则生成一个新的。
     */
    public function generateCode(): Response
    {
        $code = $this->userInviteService->generateCode($this->authUser());

        return ApiResponse::ok(['invite_code' => $code], (string) $this->request->traceId);
    }

    public function invitees(): Response
    {
        $query = $this->request->get();
        $this->validate($query, UserInviteeListValidate::class);

        $result = $this->userInviteService->listInvitees($this->authUser(), $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /api/user/invite/summary`：邀请概况聚合视图（阶段 19「邀请
     * 奖励与多级分佣体系」计划任务包 19I-2）。无查询参数，出现任意查询键
     * 一律 422（同本类其它端点的严格校验口径）。
     */
    public function summary(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->userInviteService->summary($this->authUser());

        return ApiResponse::ok($result, (string) $this->request->traceId);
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
