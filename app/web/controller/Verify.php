<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\captcha\LegacyCaptchaSession;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * v10 `index.php/verify/index`（`application/index/controller/Verify.php`）：图形验证码图片，旧入口
 * `api.php/user/login`、`register` 的 `verify` 参数按同一会话 Cookie 校验。
 */
final class Verify extends BaseController
{
    /** 会话 Cookie 有效期：会话里只存「当前这张图」的标识，过期由 Valkey TTL 管，Cookie 只需覆盖一次填表。 */
    private const COOKIE_TTL = 86400;

    public function __construct(
        App $app,
        private readonly LegacyCaptchaSession $session,
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        /** @var array{rate_max: int, rate_window: int} $cfg */
        $cfg = $this->configService->get('captcha');
        $this->rateLimiter->assert(
            'captcha_generate',
            'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($this->request)),
            (int) $cfg['rate_max'],
            (int) $cfg['rate_window'],
        );

        $issued   = $this->session->issue($this->request);
        $response = Response::create($issued['png'], 'html', 200)
            ->contentType('image/png', '')
            ->header(['Cache-Control' => 'no-store, no-cache, must-revalidate']);

        if ($issued['new_sid'] !== null) {
            $response->cookie(LegacyCaptchaSession::COOKIE, $issued['new_sid'], [
                'expire'   => self::COOKIE_TTL,
                'path'     => '/',
                'secure'   => $this->request->isSsl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        return $response;
    }
}
