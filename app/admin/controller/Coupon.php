<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\coupon\CouponService;
use app\common\util\ApiResponse;
use app\common\validate\CouponIdsValidate;
use app\common\validate\CouponListValidate;
use app\common\validate\CouponWriteValidate;
use think\App;
use think\Response;

/**
 * 后台优惠券维护（docs/contracts/admin-coupon.md，阶段 11「会员变现」
 * 计划任务包 11D「优惠券 + 秒杀」），权限点
 * `coupon.read`/`coupon.create`/`coupon.update`/`coupon.delete`。只做
 * 「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\coupon\CouponService`。
 */
final class Coupon extends BaseController
{
    public function __construct(App $app, private readonly CouponService $couponService)
    {
        parent::__construct($app);
    }

    /**
     * 阶段 18R「列表筛选参数与批量操作」计划新增 `status`/`scene`/`type`/
     * `wd` 筛选，阶段 19W「后台运营补齐（二）」计划补 `validity`，未知
     * 查询键 422（口径同 `app\admin\controller\Order`）。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, CouponListValidate::class);

        $allowedKeys = ['status' => true, 'scene' => true, 'type' => true, 'validity' => true, 'wd' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        if (array_key_exists('status', $query)) {
            $filters['status'] = (int) $query['status'];
        }
        foreach (['scene', 'type', 'validity', 'wd'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->couponService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CouponWriteValidate::class);

        $coupon = $this->couponService->create($data);

        return ApiResponse::ok($coupon, (string) $this->request->traceId, 201);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, CouponWriteValidate::class);

        $coupon = $this->couponService->update($id, $data);

        return ApiResponse::ok($coupon, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->couponService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/coupons`（阶段 19W「后台运营补齐（二）」计划）：
     * 批量物理删除，写法照抄 `app\admin\controller\Link::destroyBatch()`。
     */
    public function destroyBatch(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, CouponIdsValidate::class);

        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->couponService->deleteMany(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
