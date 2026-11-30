<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\trade\CashService;
use app\common\service\trade\OrderService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 前台会员中心「充值订单」「提现」（阶段 19「运维支撑与合规收尾」计划
 * 任务包 19U「前台会员中心」，对齐总表 P1-1 + P2-14，v10 事实：
 * `User::orders()`/`order_info()`/`cash()`）。充值下单走既有
 * `POST /api/trade/orders`，提现申请/撤销走既有
 * `POST /api/cash/apply`/`POST /api/cash/{id}/cancel`，均不在这里
 * 重复实现。
 *
 * `orders()`/`order_info()` 依赖阶段 19U 新增的
 * `OrderService::listOwn()`（
 * P2-14「我的充值订单列表」）。
 */
final class UserTrade extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly OrderService $orderService,
        private readonly CashService $cashService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `GET /user/orders`：本人充值订单列表。 */
    public function orders(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data           = $this->baseEnvelope();
        $data['orders'] = $this->orderService->listOwn($user->id, $this->page(), $this->perPage());

        return ThemeRenderer::render($this->app, 'user/orders', $data);
    }

    /** `GET /user/order-info?code=<订单号>`：本人充值订单详情，查无此单/不属于自己一律 404。 */
    public function orderInfo(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $code = trim((string) $this->request->get('code', ''));
        if ($code === '') {
            $code = trim((string) $this->request->get('order_code', ''));
        }
        if ($code === '') {
            abort(404);
        }

        $data          = $this->baseEnvelope();
        $data['order'] = $this->callServiceOrAbort(fn () => $this->orderService->showOrder($user->id, $code));

        return ThemeRenderer::render($this->app, 'user/order_info', $data);
    }

    /**
     * `GET /user/order_info?order_id=<订单 id>`：v10 旧链接。先过登录门闸（未登录跳登录页，不带任何参数，
     * 不让游客借 id 探出订单号）；本人订单 302 到 `/user/order-info?code=`（目标随登录会员而变，不用 301），其余 404。
     */
    public function orderInfoById(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        $code = $this->orderService->codeOwnedBy($guard->id, abs((int) $this->request->get('order_id', 0)));
        if ($code === null) {
            throw new HttpException(404);
        }

        return redirect('/user/order-info?code=' . rawurlencode($code));
    }

    /** `GET /user/cash`：本人提现申请列表；申请/撤销走既有 API。 */
    public function cash(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        // v10 `limit<20 → 20`，记录按页链接翻页。
        $limit        = min(self::MAX_PER_PAGE, max(self::DEFAULT_PER_PAGE, (int) $this->request->get('limit', self::DEFAULT_PER_PAGE)));
        $data         = $this->baseEnvelope();
        $data['cash'] = $this->cashService->pageData($user->id, $this->page(), $limit);
        $data['tab']  = $this->request->get('tab') === 'list' ? 'list' : '';

        return ThemeRenderer::render($this->app, 'user/cash', $data);
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    private function perPage(): int
    {
        return min(self::MAX_PER_PAGE, max(1, (int) $this->request->get('per_page', self::DEFAULT_PER_PAGE)));
    }
}
