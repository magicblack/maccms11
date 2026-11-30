<?php

declare(strict_types=1);

namespace app\admin\controller\concerns;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\contentbatch\ContentBatchTaskService;
use app\common\util\ApiResponse;
use think\Response;

/**
 * 内容批量端点的分流：`filter` 模式登记后台任务（返回任务详情，同仓库其它异步端点用 200），`ids` 模式同步执行（行为不变）。
 * `delete` 额外要求 `<资源>.delete` 权限（路由只挂 `.update`）。
 */
trait DispatchesContentBatch
{
    /**
     * @param callable(array<string, mixed>): array<string, mixed> $syncBatch
     */
    private function dispatchContentBatch(string $resource, string $permission, callable $syncBatch): Response
    {
        $data  = (array) $this->request->post();
        $admin = $this->request->authUser;
        if (($data['delete'] ?? null) === true && (!$admin instanceof Admin || !$admin->hasPermission($permission . '.delete'))) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        if (array_key_exists('filter', $data) && !array_key_exists('ids', $data)) {
            $result = app(ContentBatchTaskService::class)->submit($resource, $data, $admin instanceof Admin ? (int) $admin->id : null);

            return ApiResponse::ok($result, (string) $this->request->traceId);
        }

        return ApiResponse::ok($syncBatch($data), (string) $this->request->traceId);
    }

    private function contentBatchTask(string $resource, int $id): Response
    {
        return ApiResponse::ok(app(ContentBatchTaskService::class)->detail($resource, $id), (string) $this->request->traceId);
    }
}
