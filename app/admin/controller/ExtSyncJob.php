<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\ext\ExtSyncJobService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台外部数据源同步任务 CRUD（docs/contracts/openapi.yaml admin-ext
 * 标签，阶段 8「采集与数据交换」计划任务包 8E，权限点
 * `ext.read`/`ext.create`/`ext.update`/`ext.delete`）。投递时机由
 * `php think collect:dispatch-due` 负责，本控制器只做配置 CRUD。
 */
final class ExtSyncJob extends BaseController
{
    public function __construct(App $app, private readonly ExtSyncJobService $syncJobService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->syncJobService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->syncJobService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->syncJobService->create($data), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->syncJobService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->syncJobService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
