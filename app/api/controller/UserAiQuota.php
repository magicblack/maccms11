<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\AiMemberQuotaService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 会员 AI 用量。登录态可选（`resolveRequestUser()`）：
 * 游客与无效令牌都按游客返回 `login_required`，供前台在 AI 入口处提示「登录后可用」；业务全部在 `AiMemberQuotaService`。
 */
final class UserAiQuota extends BaseController
{
    public function __construct(
        App $app,
        private readonly AiMemberQuotaService $quotaService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    /** `GET /api/users/me/quota`。不接受查询参数（同仓库前台端点「未知查询键 422」口径）。 */
    public function show(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $user = $this->userAuthService->resolveRequestUser($this->request);

        return ApiResponse::ok($this->quotaService->summary($user === null ? 0 : (int) $user->id), (string) $this->request->traceId);
    }
}
