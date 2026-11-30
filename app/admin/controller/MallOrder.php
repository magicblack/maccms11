<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\MallOrderService;
use app\common\util\ApiResponse;
use app\common\validate\AdminMallOrderCompleteValidate;
use app\common\validate\AdminMallOrderListValidate;
use think\App;
use think\Response;

/**
 * 后台积分商城订单查询与实物发货登记（docs/contracts/admin-points.md
 * 「积分商城」一节，阶段 11「会员变现」计划任务包 11E「积分商城 +
 * 提现」），权限点 `mall.order.read`/`mall.order.manage`。业务逻辑在
 * `app\common\service\trade\MallOrderService`。
 */
final class MallOrder extends BaseController
{
    public function __construct(App $app, private readonly MallOrderService $mallOrderService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminMallOrderListValidate::class);

        if (array_diff_key($query, ['status' => true, 'user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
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

        $result = $this->mallOrderService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/mall/orders/{id}/complete`：实物发货后手动标记完成。
     */
    public function complete(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminMallOrderCompleteValidate::class);

        if (array_diff_key($data, ['delivery' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $delivery = array_key_exists('delivery', $data) && is_array($data['delivery']) ? $data['delivery'] : [];

        $result = $this->mallOrderService->complete($id, $delivery);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
