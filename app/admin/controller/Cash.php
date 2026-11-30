<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\trade\CashService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\AdminCashIdsValidate;
use app\common\validate\AdminCashListValidate;
use think\App;
use think\Response;

/**
 * 后台提现审核（docs/contracts/admin-points.md「提现」一节，阶段 11
 * 「会员变现」计划任务包 11E「积分商城 + 提现」），权限点
 * `cash.read`/`cash.manage`。业务逻辑在
 * `app\common\service\trade\CashService`——审核链路的状态机（条件更新
 * 防止同一笔被审两次）与积分冻结/解冻/结算全部在那里，本控制器只做
 * 「校验形状 → 调用 Service → 出参」。
 */
final class Cash extends BaseController
{
    public function __construct(
        App $app,
        private readonly CashService $cashService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminCashListValidate::class);

        if (array_diff_key($query, ['status' => true, 'user_id' => true, 'keyword' => true, 'page' => true, 'per_page' => true]) !== []) {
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
        if (array_key_exists('keyword', $query)) {
            $filters['keyword'] = (string) $query['keyword'];
        }

        $result = $this->cashService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/cash/approve`：按 `{ids}` 批量审核通过，业务规则在 `CashService::approveMany()`。
     */
    public function approveBatch(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminCashIdsValidate::class);
        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        return ApiResponse::ok($this->cashService->approveMany(array_map('intval', (array) $data['ids']), $adminId), (string) $this->request->traceId);
    }

    /**
     * `POST /admin/cash/{id}/approve`：审核通过。
     */
    public function approve(int $id): Response
    {
        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        $result = $this->cashService->approve($id, $adminId);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/cash/{id}/reject`：驳回。
     */
    public function reject(int $id): Response
    {
        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        $result = $this->cashService->reject($id, $adminId);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/cash`：`{ids}` 或 `{all:true}`，权限点 `cash.delete`。
     * 任意状态物理删除；待审核的同时把冻结积分退回可用（v10 `Cash::delData()`）。
     */
    public function destroy(): Response
    {
        $deleted = $this->cashService->adminDelete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
