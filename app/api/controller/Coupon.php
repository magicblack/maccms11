<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\coupon\CouponService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 前台优惠券（docs/contracts/api-coupon.md，阶段 11「会员变现」计划
 * 任务包 11D「优惠券 + 秒杀」）。只做「校验形状 → 调用 Service → 出参」，
 * 业务规则全部在 `app\common\service\coupon\CouponService`。
 */
final class Coupon extends BaseController
{
    public function __construct(App $app, private readonly CouponService $couponService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /api/coupons`：当前可领取的优惠券列表。
     */
    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->couponService->listClaimable($this->authUser()->id, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /api/coupons/mine`：当前会员已领取的优惠券。
     */
    public function mine(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->couponService->myCoupons($this->authUser()->id, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /api/coupons/:id/claim`：领取优惠券。
     */
    public function claim(int $id): Response
    {
        $result = $this->couponService->claim($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
