<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\ext\ExtProviderService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台外部数据源提供方 CRUD（docs/contracts/openapi.yaml admin-ext 标签，
 * 阶段 8「采集与数据交换」计划任务包 8E，权限点 `ext.read`/`ext.create`/
 * `ext.update`/`ext.delete`）。只做入参校验形状 → 调用 Service → 出参，
 * 业务规则全部在 `ExtProviderService`。
 */
final class ExtProvider extends BaseController
{
    public function __construct(App $app, private readonly ExtProviderService $providerService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->providerService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->providerService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->providerService->create($data), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->providerService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->providerService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
