<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\notify\NotifyService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\NotifyAdminListValidate;
use app\common\validate\NotifyCreateValidate;
use think\App;
use think\Response;

/**
 * 后台站内通知管理（docs/contracts/openapi.yaml admin-notify 标签，阶段 10
 * 「通知体系」计划任务包 10A），权限点 `notify.read`/`notify.create`/
 * `notify.delete`。只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\notify\NotifyService`。
 */
final class Notification extends BaseController
{
    public function __construct(App $app, private readonly NotifyService $notifyService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, NotifyAdminListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'type' => true, 'is_read' => true, 'keyword' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->notifyService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, NotifyCreateValidate::class);

        $id = $this->notifyService->adminCreate($this->authAdmin()->id, $data);

        return ApiResponse::ok(['id' => $id], (string) $this->request->traceId, 201);
    }

    public function destroy(int $id): Response
    {
        $count = $this->notifyService->adminDelete($id);

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/notifications`：`{ids}` 或 `{all: true}`。
     */
    public function batchDestroy(): Response
    {
        $count = $this->notifyService->adminBatchDelete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    /**
     * `PATCH /admin/notifications/{id}`：请求体只能是 `{read}`。
     */
    public function update(int $id): Response
    {
        $data = (array) $this->request->patch();
        if (array_keys($data) !== ['read'] || !in_array($data['read'], [0, 1, true, false], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $item = $this->notifyService->adminSetRead($id, (bool) $data['read']);

        return ApiResponse::ok($item, (string) $this->request->traceId);
    }

    /**
     * 当前请求的管理员——路由层 `AdminAuth` 中间件已保证鉴权通过才会进到
     * 这里（同 `app\admin\middleware\AdminPermission` 的既有取法）。
     */
    private function authAdmin(): Admin
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return $admin;
    }
}
