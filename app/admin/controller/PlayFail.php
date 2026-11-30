<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\playfail\PlayFailAdminService;
use app\common\service\playfail\PlayFailBatchService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台播放失败反馈管理（docs/contracts/openapi.yaml admin-play-fail 标签，
 * docs/contracts/admin-links.md「播放失败反馈」一节，阶段 12「后台管理
 * 全集」计划任务包 12C）。计数列只读，能改的只有 `status`；批量清理见
 * `PlayFailAdminService::cleanup()` 文档。
 *
 * ：按筛选批量处置（preview / batch / batch-tasks）见
 * `PlayFailBatchService`；路由只挂 playfail 权，处置影片的 `vod.update`
 * 在控制器内二次判定（仅 playfail 权限不能开跑）。
 */
final class PlayFail extends BaseController
{
    public function __construct(App $app, private readonly PlayFailAdminService $service, private readonly PlayFailBatchService $batchService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $result = $this->service->list($this->request->get());

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        if (array_diff_key($data, ['status' => true]) !== [] || !array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $row = $this->service->updateStatus($id, $data['status']);

        return ApiResponse::ok($row, (string) $this->request->traceId);
    }

    public function cleanup(): Response
    {
        $data = (array) $this->request->post();

        if (array_diff_key($data, ['before' => true]) !== [] || !array_key_exists('before', $data) || !is_string($data['before'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->service->cleanup($data['before']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 按 ids 删除，不看处理状态。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        if (array_diff_key($data, ['ids' => true]) !== [] || !array_key_exists('ids', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['deleted' => $this->service->deleteByIds($data['ids'])], (string) $this->request->traceId);
    }

    /**
     * 清空全表。
     */
    public function clear(): Response
    {
        if ((array) $this->request->post() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['deleted' => $this->service->clearAll()], (string) $this->request->traceId);
    }

    /**
     * ：只读预检（preview）。路由只挂 `playfail.read`，处置影片
     * 的 `vod.update` 在控制器内二次判定。
     */
    public function preview(): Response
    {
        $this->assertCanModifyVods();

        return ApiResponse::ok($this->batchService->preview((array) $this->request->post()), (string) $this->request->traceId);
    }

    /**
     * ：按筛选批量处置（异步任务）。路由只挂 `playfail.update`，
     * 处置影片的 `vod.update` 在控制器内二次判定。
     */
    public function batch(): Response
    {
        $this->assertCanModifyVods();

        $admin = $this->request->authUser;

        return ApiResponse::ok($this->batchService->submit((array) $this->request->post(), $admin instanceof Admin ? (int) $admin->id : null), (string) $this->request->traceId);
    }

    /**
     * ：任务进度 / 刷新复看。
     */
    public function batchTask(int $id): Response
    {
        return ApiResponse::ok($this->batchService->detail($id), (string) $this->request->traceId);
    }

    /**
     * ：次要路径（当页勾选补刀）。路由只挂 `playfail.update`，
     * 处置影片的 `vod.update` 在控制器内二次判定；≤1000 条同步执行。
     */
    public function batchSelected(): Response
    {
        $this->assertCanModifyVods();

        return ApiResponse::ok($this->batchService->applySelected((array) $this->request->post()), (string) $this->request->traceId);
    }

    /**
     * 处置影片需要 `vod.update`（本仓库回收操作 `POST /admin/vods/recycle`
     * 也复用该权限点，无独立 `.recycle` 点）；仅 playfail 权限拒绝。
     */
    private function assertCanModifyVods(): void
    {
        $admin = $this->request->authUser;
        if (!$admin instanceof Admin || !$admin->hasPermission('vod.update')) {
            throw new ApiException(ErrorCode::Forbidden);
        }
    }
}
