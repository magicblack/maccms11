<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\points\PointsLedgerService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\AdminPointsAdjustValidate;
use app\common\validate\AdminPointsGlobalLedgerListValidate;
use app\common\validate\PointsLedgerListValidate;
use think\App;
use think\Response;

/**
 * 后台积分（docs/contracts/admin-points.md，阶段 11「会员变现」计划任务包
 * 11A「积分体系与流水台账」），权限点 `points.read`/`points.update`。只做
 * 「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\points\PointsLedgerService`。
 */
final class Points extends BaseController
{
    public function __construct(
        App $app,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /admin/users/:id/points/ledger`：单个会员的流水，只读。
     */
    public function userLedger(int $id): Response
    {
        $query = $this->request->get();
        $this->validate($query, PointsLedgerListValidate::class);

        if (array_diff_key($query, ['biz_type' => true, 'start_date' => true, 'end_date' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = ['user_id' => $id];
        foreach (['biz_type', 'start_date', 'end_date'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->pointsLedgerService->adminLedger($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/users/:id/points/adjust`：人工调账，写台账、记操作管理员、
     * 限频、单次绝对值有上限。
     */
    public function adjust(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminPointsAdjustValidate::class);

        if (array_diff_key($data, ['delta' => true, 'remark' => true, 'idempotency_key' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        $result = $this->pointsLedgerService->adminAdjust(
            $adminId,
            $id,
            (int) $data['delta'],
            array_key_exists('remark', $data) ? (string) $data['remark'] : '',
            (string) $data['idempotency_key'],
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/points/ledger`：全站流水，只读，可按 `user_id`/`biz_type`/
     * 时间范围筛选。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminPointsGlobalLedgerListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'biz_type' => true, 'commission_level' => true, 'start_date' => true, 'end_date' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['user_id', 'biz_type', 'commission_level', 'start_date', 'end_date'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = in_array($key, ['user_id', 'commission_level'], true) ? (int) $query[$key] : (string) $query[$key];
            }
        }

        $result = $this->pointsLedgerService->adminLedger($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/points/ledger`：`{ids}` 或 `{all:true}`，权限点
     * `points.delete`。只删流水行，不改会员余额。
     */
    public function destroy(): Response
    {
        $deleted = $this->pointsLedgerService->adminDeleteLedger(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
