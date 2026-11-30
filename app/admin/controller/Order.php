<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\PaymentAdminService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\AdminOrdersListValidate;
use think\App;
use think\Response;

/**
 * 储值订单只读列表与详情（阶段 15「API 平台」计划任务包 15E，补 P0 缺口：
 * 此前 `/admin/orders` 不存在，`app/admin/` 零处引用 `payment_order`，
 * 站长无法对账）。权限点 `order.read`。只读，不提供任何写操作——改订单
 * 状态不在本包范围。业务逻辑在
 * `app\common\service\trade\PaymentAdminService`。
 */
final class Order extends BaseController
{
    public function __construct(App $app, private readonly PaymentAdminService $paymentAdminService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/orders`：可按 `status`/`pay_type`/`user_id`/`code`/
     * `start_date`+`end_date` 筛选。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminOrdersListValidate::class);

        $allowedKeys = ['status' => true, 'pay_type' => true, 'user_id' => true, 'code' => true, 'start_date' => true, 'end_date' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['status', 'user_id'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (int) $query[$key];
            }
        }
        foreach (['pay_type', 'code', 'start_date', 'end_date'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->paymentAdminService->adminListOrders($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/orders/{id}`。
     */
    public function show(int $id): Response
    {
        $result = $this->paymentAdminService->adminShowOrder($id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/orders`：`{ids}` 或 `{all:true}`，权限点 `order.delete`。
     */
    public function destroy(): Response
    {
        $deleted = $this->paymentAdminService->adminDeleteOrders(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
