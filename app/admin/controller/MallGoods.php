<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\MallGoodsService;
use app\common\util\ApiResponse;
use app\common\validate\MallGoodsIdsValidate;
use app\common\validate\MallGoodsListValidate;
use app\common\validate\MallGoodsWriteValidate;
use think\App;
use think\Response;

/**
 * 后台积分商城商品维护（docs/contracts/admin-points.md「积分商城」一节，
 * 阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」），权限点
 * `mall.read`/`mall.create`/`mall.update`/`mall.delete`。纯字典 CRUD，
 * 业务逻辑在 `app\common\service\trade\MallGoodsService`。
 */
final class MallGoods extends BaseController
{
    public function __construct(App $app, private readonly MallGoodsService $mallGoodsService)
    {
        parent::__construct($app);
    }

    /**
     * 阶段 19W「后台运营补齐（二）」计划新增 `status`/`type`/`wd` 筛选，
     * 未知查询键 422（口径同 `app\admin\controller\Coupon`）。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, MallGoodsListValidate::class);

        $allowedKeys = ['status' => true, 'type' => true, 'wd' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['status', 'type', 'wd'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = $key === 'status' ? (int) $query[$key] : (string) $query[$key];
            }
        }

        $result = $this->mallGoodsService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, MallGoodsWriteValidate::class);

        $goods = $this->mallGoodsService->create($data);

        return ApiResponse::ok($goods, (string) $this->request->traceId, 201);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, MallGoodsWriteValidate::class);

        $goods = $this->mallGoodsService->update($id, $data);

        return ApiResponse::ok($goods, (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/mall/goods`：按 `ids` 批量删除，未知键 422。
     */
    public function batchDestroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, MallGoodsIdsValidate::class);
        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->mallGoodsService->deleteMany(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->mallGoodsService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
