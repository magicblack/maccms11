<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\trade\MallGoodsService;
use app\common\service\trade\MallOrderService;
use app\common\util\ApiResponse;
use app\common\validate\MallRedeemValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 前台积分商城（docs/contracts/api-points.md「积分商城」一节，阶段 11
 * 「会员变现」计划任务包 11E「积分商城 + 提现」）。只做「校验形状 →
 * 调用 Service → 出参」，业务规则全部在
 * `app\common\service\trade\{MallGoodsService,MallOrderService}`。
 */
final class Mall extends BaseController
{
    public function __construct(
        App $app,
        private readonly MallGoodsService $mallGoodsService,
        private readonly MallOrderService $mallOrderService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /api/mall/goods`：上架商品列表。
     */
    public function goods(): Response
    {
        $query = $this->request->get();
        $this->validate($query, Pagination::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->mallGoodsService->listForUser($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /api/mall/orders`：兑换下单。
     */
    public function createOrder(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, MallRedeemValidate::class);

        if (array_diff_key($data, ['goods_id' => true, 'quantity' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $quantity = array_key_exists('quantity', $data) ? (int) $data['quantity'] : 1;

        $result = $this->mallOrderService->redeem($this->authUser()->id, (int) $data['goods_id'], $quantity);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /api/mall/orders`：本人兑换订单列表。
     */
    public function orders(): Response
    {
        $query = $this->request->get();
        $this->validate($query, Pagination::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->mallOrderService->listOwn($this->authUser()->id, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /api/mall/orders/{id}`：本人兑换订单查询。
     */
    public function showOrder(int $id): Response
    {
        $result = $this->mallOrderService->showOwn($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
