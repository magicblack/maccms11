<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\FollowService;
use app\common\util\ApiResponse;
use app\common\validate\AdminFollowListValidate;
use app\common\validate\AdminFollowStatusValidate;
use think\App;
use think\Response;

/**
 * 后台关注关系只读查看 + 批量删除 + 批量设置状态（docs/contracts/openapi.yaml
 * admin-follow 标签，阶段 9「互动与社交」计划任务包 9E；批量删除为阶段
 * 19「运维支撑与合规收尾」计划任务包 19S 新增）。权限点：只读
 * `social.read`，删除 `social.delete`，设置状态 `social.update`。
 */
final class Follow extends BaseController
{
    public function __construct(App $app, private readonly FollowService $followService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminFollowListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'follow_uid' => true, 'status' => true, 'mutual' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->followService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/follows`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S）：`{pairs: [{user_id, follow_uid}]}`，形状与业务规则全部在
     * `FollowService::adminBatchDelete()`（该方法自行 422，控制器不重复
     * 校验形状）。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();

        if (array_diff_key($data, ['pairs' => true]) !== [] || !array_key_exists('pairs', $data) || !is_array($data['pairs'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->followService->adminBatchDelete($data['pairs']);

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    /**
     * `PATCH /admin/follows/status`：
     * `{pairs: [{user_id, follow_uid}], status: 0|1}`。顶层形状在这里校验，`pairs` 逐项校验与
     * 业务规则全部在 `FollowService::adminSetStatus()`。
     */
    public function status(): Response
    {
        $data = (array) $this->request->patch();

        if (array_diff_key($data, ['pairs' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, AdminFollowStatusValidate::class);

        $changed = $this->followService->adminSetStatus($data['pairs'], (int) $data['status']);

        return ApiResponse::ok(['changed' => $changed], (string) $this->request->traceId);
    }
}
