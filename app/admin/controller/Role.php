<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\RoleListFilter;
use app\common\service\RoleService;
use app\common\util\ApiResponse;
use app\common\validate\RoleIdsValidate;
use app\common\validate\RoleListValidate;
use think\App;
use think\Response;

/**
 * 后台角色管理（docs/contracts/openapi.yaml admin-role 标签，阶段 4A
 * 「演员与角色后台」计划任务 4A-2）。这里的“角色”是影视角色（v10 `mac_role`），
 * 不是后台权限角色。
 *
 * 只做入参校验 → 调用 app\common\service\RoleService → ApiResponse，与
 * `app\admin\controller\Actor` 同一模式。
 */
final class Role extends BaseController
{
    public function __construct(App $app, private readonly RoleService $roleService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, RoleListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $vodId   = array_key_exists('vod_id', $query) ? (int) $query['vod_id'] : null;

        unset($query['page'], $query['per_page'], $query['vod_id']);
        $filter = RoleListFilter::fromArray($query);

        $result = $this->roleService->list($vodId, $filter, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->roleService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->roleService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->roleService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, RoleIdsValidate::class);

        $count = $this->roleService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, RoleIdsValidate::class);

        $count = $this->roleService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, RoleIdsValidate::class);

        $count = $this->roleService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->post();

        $result = $this->roleService->batch($data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
