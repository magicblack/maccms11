<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\captcha\CaptchaService;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 图形验证码（docs/contracts/openapi.yaml api-captcha 标签，阶段 19「运维
 * 支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」）。免鉴权公开
 * 端点，按来源 IP 限频（复用既有 `SocialRateLimiter`，域 `captcha_generate`）。
 */
final class Captcha extends BaseController
{
    public function __construct(
        App $app,
        private readonly CaptchaService $captchaService,
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
        parent::__construct($app);
    }

    public function show(): Response
    {
        /** @var array{rate_max: int, rate_window: int} $cfg */
        $cfg = $this->configService->get('captcha');

        $this->rateLimiter->assert(
            'captcha_generate',
            'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($this->request)),
            (int) $cfg['rate_max'],
            (int) $cfg['rate_window'],
        );

        $data = $this->captchaService->generate();

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
