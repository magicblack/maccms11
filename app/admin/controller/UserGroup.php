<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\UserGroupService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台会员组管理（docs/contracts/openapi.yaml admin-user-group 标签，
 * 阶段 7「用户与账号」计划任务包 7A）。只做入参校验 → 调用
 * `app\common\service\UserGroupService` → 出参，业务规则全部在 Service。
 */
final class UserGroup extends BaseController
{
    public function __construct(App $app, private readonly UserGroupService $userGroupService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->userGroupService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->userGroupService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->userGroupService->create($data), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->userGroupService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->userGroupService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
