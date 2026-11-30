<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin as AdminModel;
use app\common\service\AdminManageService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台管理员账号管理（docs/contracts/admin-admins.md，阶段 12「后台管理
 * 全集」计划任务包 12A，`/admin/admins` 标签，权限点
 * `admin.read`/`admin.update`/`admin.delete`）。只做入参校验 → 调用
 * `app\common\service\AdminManageService` → 出参，业务规则（含"最后一个
 * 可登录超管保护"/口令 SecretMask/禁止自我提权三条硬要求）全部在 Service。
 */
final class Admin extends BaseController
{
    public function __construct(App $app, private readonly AdminManageService $adminManageService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query   = $this->request->get();
        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);
        unset($query['page'], $query['per_page']);

        $result = $this->adminManageService->list($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->adminManageService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->adminManageService->create($data, $this->currentAdminId());

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->adminManageService->update($id, $data, $this->currentAdminId());

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->adminManageService->delete($id, $this->currentAdminId());

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->adminManageService->updateStatus($id, $data, $this->currentAdminId());

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function updatePassword(int $id): Response
    {
        $data = (array) $this->request->put();

        $this->adminManageService->updatePassword($id, $data, $this->currentAdminId());

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * 当前登录管理员 id（`AdminAuth` 中间件已写入 `$request->authUser`）。
     */
    private function currentAdminId(): int
    {
        /** @var AdminModel $admin */
        $admin = $this->request->authUser;

        return (int) $admin->id;
    }
}
