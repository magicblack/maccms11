<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\service\cj\CjContentService;
use app\common\util\ApiResponse;
use app\common\validate\ConcernsStrictIntegers;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台自定义规则采集·暂存内容查看/删除（docs/contracts/openapi.yaml
 * admin-cj 标签，阶段 8「采集与数据交换」计划 8D，权限点 `cj.read`/
 * `cj.delete`）。三阶段启动见 `app\admin\controller\Cj`。
 */
final class CjContent extends BaseController
{
    use ConcernsStrictIntegers;

    public function __construct(App $app, private readonly CjContentService $contentService)
    {
        parent::__construct($app);
    }

    /**
     * 按节点分页列出暂存内容，可选 `status`（pending_content/pending_publish/published）过滤。
     */
    public function index(int $nodeId): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $statusParam = $this->request->get('status');
        $status      = null;
        if (is_string($statusParam) && $statusParam !== '') {
            $status = match ($statusParam) {
                'pending_content' => CjContentService::STATUS_PENDING_CONTENT,
                'pending_publish' => CjContentService::STATUS_PENDING_PUBLISH,
                'published'       => CjContentService::STATUS_PUBLISHED,
                default           => -1,
            };
            if ($status === -1) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
        }

        $result = $this->contentService->list($nodeId, $status, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->contentService->show($id), (string) $this->request->traceId);
    }

    /**
     * 删除暂存内容：`{"node_id": 1, "ids": [1,2], "all": false}`，`all=true`
     * 时忽略 `ids`，清空该节点全部暂存内容。
     */
    public function destroy(): Response
    {
        $data   = (array) $this->request->delete();
        $nodeId = $data['node_id'] ?? null;
        if (!$this->strictPosInt($nodeId)) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }

        $all = (bool) ($data['all'] ?? false);
        $ids = [];
        if (!$all) {
            $rawIds = $data['ids'] ?? [];
            if (!is_array($rawIds) || !array_is_list($rawIds)) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            foreach ($rawIds as $one) {
                if (!$this->strictPosInt($one)) {
                    return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
                }
                $ids[] = (int) $one;
            }
        }

        $deleted = $this->contentService->delete((int) $nodeId, $ids, $all);

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
