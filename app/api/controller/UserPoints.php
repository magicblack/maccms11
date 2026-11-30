<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\points\PointsLedgerService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\PointsBalanceQueryValidate;
use app\common\validate\PointsLedgerListValidate;
use think\App;
use think\Response;

/**
 * 前台积分（docs/contracts/api-points.md，阶段 11「会员变现」计划任务包
 * 11A「积分体系与流水台账」）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\points\PointsLedgerService`。
 */
final class UserPoints extends BaseController
{
    public function __construct(App $app, private readonly PointsLedgerService $pointsLedgerService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /api/user/points`：当前余额 + 最近流水分页。
     */
    public function show(): Response
    {
        $query = $this->request->get();
        $this->validate($query, PointsBalanceQueryValidate::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user    = $this->authUser();
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $balance = $this->pointsLedgerService->balance($user->id);
        $result  = $this->pointsLedgerService->myLedger($user->id, [], $page, $perPage);

        return ApiResponse::ok([
            'balance'    => $balance,
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $result['page'],
                'per_page'    => $result['per_page'],
                'total'       => $result['total'],
                'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
            ],
        ], (string) $this->request->traceId);
    }

    /**
     * `GET /api/user/points/ledger`：流水分页，可按 `biz_type`/时间范围筛选。
     */
    public function ledger(): Response
    {
        $query = $this->request->get();
        $this->validate($query, PointsLedgerListValidate::class);

        if (array_diff_key($query, ['biz_type' => true, 'start_date' => true, 'end_date' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user    = $this->authUser();
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['biz_type', 'start_date', 'end_date'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->pointsLedgerService->myLedger($user->id, $filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `UserRecord::authUser()` 的既有取法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }

    /**
     * `DELETE /api/user/points/ledger`：`{ids}` 或 `{all:true}`，
     * 只删本人的流水（他人的 id 静默忽略）。
     */
    public function destroy(): Response
    {
        $deleted = $this->pointsLedgerService->deleteOwnLedger($this->authUser()->id, BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
