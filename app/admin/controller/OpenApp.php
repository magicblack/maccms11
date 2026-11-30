<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\openapi\OpenApiQuotaService;
use app\common\service\openapi\OpenAppService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台第三方应用凭据 CRUD（docs/contracts/openapi.yaml admin-open-app
 * 标签，阶段 15「API 平台」计划任务包 15A「应用凭据」）。只做入参校验
 * 形状 → 调用 Service → 出参，业务规则全部在 `OpenAppService`。
 *
 * 权限点：`open_app.read`（列表/详情/用量，见 `usage()`）、
 * `open_app.update`（创建/更新/重置密钥/改状态）、`open_app.delete`
 * （删除）——与后台既有 `Admin` 控制器同一分工（创建/更新共用一个权限点，
 * 删除单独一个）。`usage()` 是阶段 15 任务包 15C「配额与限流」新增，
 * 业务规则在 `OpenApiQuotaService`。
 */
final class OpenApp extends BaseController
{
    public function __construct(
        App $app,
        private readonly OpenAppService $openAppService,
        private readonly OpenApiQuotaService $quotaService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query   = $this->request->get();
        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->openAppService->list($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->openAppService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->openAppService->create($data), (string) $this->request->traceId, 201);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->openAppService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->openAppService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function resetSecret(int $id): Response
    {
        return ApiResponse::ok($this->openAppService->resetSecret($id), (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->openAppService->updateStatus($id, $data), (string) $this->request->traceId);
    }

    /**
     * 近 N 天用量与被拒次数（阶段 15C，权限点复用 `open_app.read`）。先按
     * `id` 查一次详情确保应用存在（404），再交给 `OpenApiQuotaService`
     * 校验查询串形状并聚合。
     */
    public function usage(int $id): Response
    {
        $this->openAppService->detail($id);

        $query = $this->request->get();

        return ApiResponse::ok($this->quotaService->usageReport($id, $query), (string) $this->request->traceId);
    }
}
