<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\seckill\SeckillService;
use app\common\util\ApiResponse;
use app\common\validate\SeckillIdsValidate;
use app\common\validate\SeckillListValidate;
use app\common\validate\SeckillStatusValidate;
use app\common\validate\SeckillWriteValidate;
use think\App;
use think\Response;

/**
 * 后台秒杀活动维护（docs/contracts/admin-seckill.md，阶段 11「会员变现」
 * 计划任务包 11D「优惠券 + 秒杀」），权限点
 * `seckill.read`/`seckill.create`/`seckill.update`/`seckill.delete`。
 * 只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\seckill\SeckillService`。
 */
final class Seckill extends BaseController
{
    public function __construct(App $app, private readonly SeckillService $seckillService)
    {
        parent::__construct($app);
    }

    /**
     * 阶段 18R「列表筛选参数与批量操作」计划新增 `status`/`wd` 筛选，未知
     * 查询键 422（口径同 `app\admin\controller\Coupon`）。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, SeckillListValidate::class);

        $allowedKeys = ['status' => true, 'wd' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        if (array_key_exists('status', $query)) {
            $filters['status'] = (int) $query['status'];
        }
        if (array_key_exists('wd', $query)) {
            $filters['wd'] = (string) $query['wd'];
        }

        $result = $this->seckillService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, SeckillWriteValidate::class);

        $seckill = $this->seckillService->create($data);

        return ApiResponse::ok($seckill, (string) $this->request->traceId, 201);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, SeckillWriteValidate::class);

        $seckill = $this->seckillService->update($id, $data);

        return ApiResponse::ok($seckill, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->seckillService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/seckills`（阶段 19W「后台运营补齐（二）」计划）：
     * 批量物理删除，写法照抄 `app\admin\controller\Link::destroyBatch()`。
     */
    public function destroyBatch(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, SeckillIdsValidate::class);

        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->seckillService->deleteMany(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    /**
     * `PATCH /admin/seckills/status`：批量上架/下架，只改 `status`。
     */
    public function status(): Response
    {
        $data = (array) $this->request->patch();

        if (array_diff_key($data, ['ids' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, SeckillStatusValidate::class);

        $changed = $this->seckillService->setStatus(array_map('intval', (array) $data['ids']), (int) $data['status']);

        return ApiResponse::ok(['changed' => $changed], (string) $this->request->traceId);
    }
}
