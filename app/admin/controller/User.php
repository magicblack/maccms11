<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminUserService;
use app\common\service\UserInviteService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use app\common\validate\UserBatchDeleteValidate;
use app\common\validate\UserBatchStatusValidate;
use think\App;
use think\Response;

/**
 * 后台会员管理（docs/contracts/openapi.yaml admin-user 标签，阶段 7「用户与
 * 账号」计划任务包 7C）。只做入参校验 → 调用
 * `app\common\service\AdminUserService` → 出参，业务规则全部在 Service。
 */
final class User extends BaseController
{
    public function __construct(
        App $app,
        private readonly AdminUserService $adminUserService,
        private readonly UserInviteService $userInviteService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query   = $this->request->get();
        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);
        unset($query['page'], $query['per_page']);

        $result = $this->adminUserService->list($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->adminUserService->detail($id), (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->adminUserService->updateStatus($id, $data), (string) $this->request->traceId);
    }

    /**
     * `PUT /admin/users/batch-status`（阶段 18R「列表筛选参数与批量操作」
     * 计划 #19 节）：批量停用/启用/置待激活，业务规则与副作用全部在
     * `AdminUserService::batchStatus()`。
     */
    public function batchStatus(): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, UserBatchStatusValidate::class);

        if (array_diff_key($data, ['ids' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $updated = $this->adminUserService->batchStatus(array_map('intval', (array) $data['ids']), (int) $data['status']);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    /** `POST /admin/users/invite-codes`：无请求体，业务在 `UserInviteService`。 */
    public function generateInviteCodes(): Response
    {
        return ApiResponse::ok(['generated' => $this->userInviteService->generateMissingCodes()], (string) $this->request->traceId);
    }

    public function updateGroups(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->adminUserService->updateGroups($id, $data), (string) $this->request->traceId);
    }

    public function resetPassword(int $id): Response
    {
        $data = (array) $this->request->put();

        $this->adminUserService->resetPassword($id, $data);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/users`（阶段 19「运维支撑与合规收尾」计划任务包 19S）：
     * 后台新增会员，业务规则全部在 `AdminUserService::create()`。
     */
    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->adminUserService->create($data), (string) $this->request->traceId);
    }

    /**
     * `PUT /admin/users/{id}`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S）：编辑基础资料，业务规则全部在 `AdminUserService::updateProfile()`。
     */
    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->adminUserService->updateProfile($id, $data), (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/users`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S）：批量删除，照 v10 直接删（作者 2026-09-25 裁定），业务规则
     * 全部在 `AdminUserService::batchDelete()`。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, UserBatchDeleteValidate::class);

        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->adminUserService->batchDelete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
