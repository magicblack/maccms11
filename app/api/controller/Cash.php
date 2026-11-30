<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\trade\CashService;
use app\common\util\ApiResponse;
use app\common\validate\CashApplyValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 前台提现（docs/contracts/api-points.md「提现」一节，阶段 11「会员
 * 变现」计划任务包 11E「积分商城 + 提现」）。只做「校验形状 → 调用
 * Service → 出参」，业务规则全部在 `app\common\service\trade\CashService`。
 */
final class Cash extends BaseController
{
    public function __construct(App $app, private readonly CashService $cashService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /api/cash/apply`：提交提现申请（同一事务内冻结积分）。
     */
    public function apply(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CashApplyValidate::class);

        if (array_diff_key($data, ['points' => true, 'money' => true, 'bank_name' => true, 'bank_no' => true, 'payee_name' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // `points` 与 `money` 恰好给一个。
        if (array_key_exists('points', $data) === array_key_exists('money', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = array_key_exists('money', $data)
            ? $this->cashService->applyByMoney(
                $this->authUser()->id,
                (float) $data['money'],
                (string) $data['bank_name'],
                (string) $data['bank_no'],
                (string) $data['payee_name'],
            )
            : $this->cashService->apply(
                $this->authUser()->id,
                (int) $data['points'],
                (string) $data['bank_name'],
                (string) $data['bank_no'],
                (string) $data['payee_name'],
            );

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /api/cash`：本人提现申请列表。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, Pagination::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->cashService->listOwn($this->authUser()->id, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /api/cash/{id}`：本人提现申请查询。
     */
    public function show(int $id): Response
    {
        $result = $this->cashService->showOwn($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /api/cash/{id}/cancel`：会员自行撤销待审核的提现申请（阶段
     * 19U，见 `CashService::cancel()` 类文档）。
     */
    public function cancel(int $id): Response
    {
        $result = $this->cashService->cancel($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
