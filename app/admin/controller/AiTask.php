<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\AiTaskBoardService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAiTaskIdsValidate;
use app\common\validate\AdminAiTasksListValidate;
use think\App;
use think\Response;

/**
 * AI 内容任务看板，见 {@see AiTaskBoardService}。
 */
final class AiTask extends BaseController
{
    public function __construct(App $app, private readonly AiTaskBoardService $board)
    {
        parent::__construct($app);
    }

    /** `GET /admin/ai/tasks`：四项统计 + 分页列表，未知查询键 422。 */
    public function index(): Response
    {
        $query = (array) $this->request->get();
        if (array_diff_key($query, ['status' => true, 'page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($query, AdminAiTasksListValidate::class);

        $page   = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $status = isset($query['status']) && $query['status'] !== '' ? (string) $query['status'] : null;
        $result = $this->board->list($status, $page);

        return ApiResponse::ok([
            'stats'      => $result['stats'],
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => AiTaskBoardService::PER_PAGE,
                'total'       => $result['total'],
                'total_pages' => (int) ceil($result['total'] / AiTaskBoardService::PER_PAGE),
            ],
        ], (string) $this->request->traceId);
    }

    /** `GET /admin/ai/tasks/{id}`。 */
    public function show(int $id): Response
    {
        return ApiResponse::ok($this->board->show($id), (string) $this->request->traceId);
    }

    /** `DELETE /admin/ai/tasks/{id}`：不存在（或不是 AI 内容任务）404。 */
    public function destroy(int $id): Response
    {
        $result = $this->board->delete([$id]);
        if ($result['deleted'] === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** `DELETE /admin/ai/tasks`：批量，`ids` 里不是 AI 内容任务的跳过，`deleted` 为实际删除数。 */
    public function batchDestroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, AdminAiTaskIdsValidate::class);

        return ApiResponse::ok($this->board->delete(array_values(array_map('intval', (array) $data['ids']))), (string) $this->request->traceId);
    }
}
