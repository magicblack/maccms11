<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\CommentService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\CommentAdminListValidate;
use app\common\validate\CommentIdsValidate;
use think\App;
use think\Response;

/**
 * 后台评论管理（docs/contracts/openapi.yaml admin-comment 标签，阶段 9
 * 「互动与社交」计划任务包 9B），权限点 `comment.read`/`comment.update`/
 * `comment.delete`。只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\social\CommentService`。
 */
final class Comment extends BaseController
{
    public function __construct(App $app, private readonly CommentService $commentService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, CommentAdminListValidate::class);

        if (array_diff_key($query, ['mid' => true, 'rid' => true, 'status' => true, 'report' => true, 'keyword' => true, 'user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->commentService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /** `GET /admin/comments/:id`。 */
    public function show(int $id): Response
    {
        return ApiResponse::ok($this->commentService->adminShow($id), (string) $this->request->traceId);
    }

    /** `PUT /admin/comments/:id`：`{content?, up?, down?}`。 */
    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->commentService->adminUpdate($id, $data), (string) $this->request->traceId);
    }

    public function audit(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CommentIdsValidate::class);

        $count = $this->commentService->audit(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function block(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CommentIdsValidate::class);

        $count = $this->commentService->block(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        // ：`{ids}` 或 `{all:true}`（v10 `admin/controller/Comment.php:76-94` 的 `all=1` 一键清空）。
        $count = $this->commentService->delete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }
}
