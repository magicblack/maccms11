<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\ShareService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\ShareCreateValidate;
use think\App;
use think\Response;

/**
 * 前台分享（docs/contracts/openapi.yaml api-share 标签，阶段 9「互动与
 * 社交」计划任务包 9C）。只做「校验形状 → 调用 Service → 出参」，业务规则
 * 全部在 `app\common\service\social\ShareService`（含要求登录的设计取舍，
 * 见该类文档）。
 */
final class Share extends BaseController
{
    public function __construct(
        App $app,
        private readonly ShareService $shareService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ShareCreateValidate::class);

        if (array_diff_key($data, ['mid' => true, 'rid' => true, 'platform' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user = $this->userAuthService->resolveRequestUser($this->request);
        $ip   = ClientIp::resolve($this->request);

        $this->shareService->store($user, $ip, $data);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
