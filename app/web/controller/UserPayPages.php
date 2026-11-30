<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyCsrfGuard;
use app\common\service\trade\MemberPayPageService;
use app\common\service\trade\PaymentDriverRegistry;
use app\common\service\UserAuthService;
use app\common\util\ClientIp;
use app\common\util\ThemeRenderer;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 前台会员中心充值页、支付页与发起支付。判定与结果在
 * {@see MemberPayPageService}，本类只做登录门闸、CSRF、调 Service、出参。
 *
 * 两个 POST（`/user/buy`、`/user/gopay`）认页面登录态（Bearer 或页面 Cookie），所以先过 {@see LegacyCsrfGuard}
 * （v10 `CsrfGuard::checkCsrf()` 的 v11 落点：`X-Requested-With` + 同源 `Origin`）。v10 未登录同样整页跳登录，
 * 不区分 GET/POST。
 */
final class UserPayPages extends MemberPageController
{
    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly MemberPayPageService $payPageService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `GET /user/buy`：充值页。 */
    public function buy(): Response
    {
        // ：游客可进（v10 `guestAllowedGetActions` 含 `buy`），看充值方式与比例；提交（POST）仍要登录，按钮点了引导登录
        $data        = $this->baseEnvelope();
        $data['pay'] = $this->payPageService->payConfig($this->optionalLogin());

        return ThemeRenderer::render($this->app, 'user/buy', $data);
    }

    /** `POST /user/buy`：建充值单或用充值卡，JSON。 */
    public function buySubmit(): Response
    {
        $guard = $this->requireWriteLogin();
        if ($guard instanceof Response) {
            return $guard;
        }
        if (($csrf = LegacyCsrfGuard::check($this->request)) !== null) {
            return $csrf;
        }

        return json($this->payPageService->buy($guard, (array) $this->request->post()));
    }

    /** `GET /user/pay?order_code=`：本人订单的支付页；不是本人的或不存在 404。 */
    public function pay(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        $order = $this->payPageService->ownOrder($guard, trim((string) $this->request->get('order_code', '')));
        if ($order === null) {
            throw new HttpException(404);
        }

        $data          = $this->baseEnvelope();
        $data['order'] = $order;
        $data['pay']   = $this->payPageService->payConfig($guard);

        return ThemeRenderer::render($this->app, 'user/pay', $data);
    }

    /** `POST /user/gopay`：为本人未支付订单发起支付；失败 JSON，成功输出跳转页或微信二维码页。 */
    public function gopay(): Response
    {
        $guard = $this->requireWriteLogin();
        if ($guard instanceof Response) {
            return $guard;
        }
        if (($csrf = LegacyCsrfGuard::check($this->request)) !== null) {
            return $csrf;
        }

        $result = $this->payPageService->gopay($guard, (array) $this->request->post(), ClientIp::resolve($this->request));
        if ($result['code'] !== 1 || !isset($result['pay_url'])) {
            return json($result);
        }

        if ($result['payment'] === PaymentDriverRegistry::WEIXIN) {
            $data            = $this->baseEnvelope();
            $data['payment'] = [
                'code_url'     => $result['pay_url'],
                'total_fee'    => number_format((float) $result['order']['price'], 2, '.', ''),
                'out_trade_no' => (string) $result['order']['code'],
            ];

            return ThemeRenderer::render($this->app, 'user/payment_weixin', $data);
        }

        // 同 api.php `payment/gopay` 的 D89：网关地址里的双引号转成 %22，不会提前结束脚本里的字符串。
        return response('<script>location.href="' . str_replace('"', '%22', $result['pay_url']) . '";</script>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
