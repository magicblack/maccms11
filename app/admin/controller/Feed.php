<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\FeedService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\AdminFeedListValidate;
use think\App;
use think\Response;

/**
 * 后台动态流只读查看 + 批量删除（docs/contracts/openapi.yaml admin-feed
 * 标签，阶段 9「互动与社交」计划任务包 9E；批量删除为阶段 19「运维支撑
 * 与合规收尾」计划任务包 19S 新增）。权限点：只读 `social.read`，删除
 * `social.delete`。不受可见性规则影响，供排查/审计使用。
 */
final class Feed extends BaseController
{
    public function __construct(App $app, private readonly FeedService $feedService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminFeedListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'type' => true, 'mid' => true, 'rid' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->feedService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/feed`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S）：批量删除，业务规则全部在 `FeedService::adminDelete()`。
     */
    public function destroy(): Response
    {
        // ：`{ids}` 或 `{all:true}`（v10 `admin/controller/Dynamics.php` 的 `all=1` 一键清空）。
        $deleted = $this->feedService->adminDelete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
