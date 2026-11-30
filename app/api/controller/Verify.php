<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\captcha\VerifyChallengeService;
use app\common\util\ApiResponse;
use app\common\validate\VerifyCheckValidate;
use think\App;
use think\Response;

/**
 * 验证码墙通行令牌签发（docs/contracts/openapi.yaml api-verify 标签，
 * 阶段 19「运维支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」）。
 * 免鉴权公开端点，业务逻辑全部在 `VerifyChallengeService`。
 */
final class Verify extends BaseController
{
    public function __construct(App $app, private readonly VerifyChallengeService $verifyChallengeService)
    {
        parent::__construct($app);
    }

    public function check(): Response
    {
        $data = $this->request->post();
        $this->validate($data, VerifyCheckValidate::class);

        $result = $this->verifyChallengeService->issue(
            (string) $data['type'],
            (string) $data['captcha_id'],
            (string) $data['captcha_code'],
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
