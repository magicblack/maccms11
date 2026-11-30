<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\PaymentAdminService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\AdminPaymentCallbacksListValidate;
use think\App;
use think\Response;

/**
 * 支付回调流水只读列表/详情 + 重放（阶段 15「API 平台」计划任务包 15E）。
 * 列表/详情权限点 `order.read`；重放权限点单独开
 * `order.replay`（比只读更严——重放虽不可能造成资损，但会真实触发生产
 * 验签/DB 条件更新代码路径，按最小权限原则单独授权，见
 * `docs/contracts/admin-payment-callbacks.md`）。业务逻辑全部在
 * `app\common\service\trade\PaymentAdminService`/
 * `app\common\service\trade\OrderService::replayNotify()`。
 */
final class PaymentCallback extends BaseController
{
    public function __construct(App $app, private readonly PaymentAdminService $paymentAdminService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/payment-callbacks`：可按 `driver`/`order_code`/
     * `source`/`start_date`+`end_date` 筛选。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminPaymentCallbacksListValidate::class);

        $allowedKeys = ['driver' => true, 'order_code' => true, 'source' => true, 'start_date' => true, 'end_date' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['driver', 'order_code', 'source', 'start_date', 'end_date'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->paymentAdminService->adminListCallbacks($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/payment-callbacks/{id}`。
     */
    public function show(int $id): Response
    {
        $result = $this->paymentAdminService->adminShowCallback($id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/payment-callbacks/{id}/replay`：只允许重放到本站的
     * 幂等处理器，不向支付网关发任何请求，见
     * `OrderService::replayNotify()` 类文档「边界行为」。流水 id 不存在
     * 时 404（请求本身无法执行）；重放执行后的业务结果（验签失败/幂等
     * 命中/首次入账）一律 200 + 结构化结果体。
     */
    public function replay(int $id): Response
    {
        $operatorIp = ClientIp::resolve($this->request);

        $result = $this->paymentAdminService->replay($id, $operatorIp);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
