<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\AiSuggestionService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAiSuggestionBatchAcceptItemValidate;
use app\common\validate\AdminAiSuggestionBatchAcceptValidate;
use app\common\validate\AdminAiSuggestionEnqueueValidate;
use app\common\validate\AdminAiSuggestionGenerateValidate;
use app\common\validate\AdminAiSuggestionsListValidate;
use think\App;
use think\Response;

/**
 * AI 标注与 SEO 建议（阶段 16「AI 与数据分析」计划任务包 16D）。业务逻辑
 * 全部在 `app\common\service\AiSuggestionService`——本控制器只做「入参
 * 校验 → 调 Service → 出参」（规范新铁律 2）。权限点：`ai_suggestion.read`
 * （列表）、`ai_suggestion.create`（批量入队）、`ai_suggestion.review`
 * （采纳/驳回/批量采纳/撤销——同一个"处理建议"动作族，不按单条/批量/
 * 撤销再拆更细的权限点）。
 */
final class AiSuggestion extends BaseController
{
    public function __construct(App $app, private readonly AiSuggestionService $aiSuggestionService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /admin/ai/suggestions`：按内容范围（`mid`+`type`+`rids`）批量
     * 入队。
     */
    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminAiSuggestionEnqueueValidate::class);

        $rids = (array) $data['rids'];

        $result = $this->aiSuggestionService->enqueue((int) $data['mid'], (string) $data['type'], $rids);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/generate`：`rids`/`types` 可选，不传 `rids` 时由 Service 按 v10 `pickPending` 自动挑选。
     */
    public function generate(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminAiSuggestionGenerateValidate::class);

        $rids  = array_key_exists('rids', $data) ? array_values(array_map('intval', (array) $data['rids'])) : null;
        $types = array_key_exists('types', $data) ? array_values(array_map(static fn (mixed $t): string => is_scalar($t) ? (string) $t : '', (array) $data['types'])) : null;

        $result = $this->aiSuggestionService->generate((int) $data['mid'], $rids, $types);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/{id}/regenerate`：重新生成失败的建议。
     */
    public function regenerate(int $id): Response
    {
        return ApiResponse::ok($this->aiSuggestionService->regenerate($id), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/ai/suggestions`：列表筛选，未知查询键 422。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAiSuggestionsListValidate::class);

        $allowedKeys = ['mid' => true, 'rid' => true, 'type' => true, 'status' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;
        $mid     = array_key_exists('mid', $query)    && $query['mid']    !== '' ? (int) $query['mid'] : null;
        $rid     = array_key_exists('rid', $query)    && $query['rid']    !== '' ? (int) $query['rid'] : null;
        $type    = array_key_exists('type', $query)   && $query['type']   !== '' ? (string) $query['type'] : null;
        $status  = array_key_exists('status', $query) && $query['status'] !== '' ? (string) $query['status'] : null;

        $result = $this->aiSuggestionService->list($mid, $rid, $type, $status, $page, $perPage);

        $totalPages = $perPage > 0 ? (int) ceil($result['total'] / $perPage) : 0;

        return ApiResponse::ok([
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => $totalPages,
            ],
        ], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/{id}/accept`。
     */
    public function accept(int $id): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->aiSuggestionService->accept($id, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/{id}/reject`。
     */
    public function reject(int $id): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->aiSuggestionService->reject($id, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/{id}/revoke`：v11 取舍 1 的可撤销窗口。
     * 计划原文列出的 5 个端点没有单列这一条——但取舍 1 明确要求"批量采纳
     * 要有二次确认与可撤销窗口"，可撤销必须有入口，本端点是这条硬性要求
     * 的必要组成部分，不是计划外的自选动作（见交付报告"取舍与范围外"）。
     */
    public function revoke(int $id): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->aiSuggestionService->revoke($id, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/suggestions/batch-accept`：二次确认见
     * `AiSuggestionService::batchAccept()` 类文档。
     */
    public function batchAccept(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminAiSuggestionBatchAcceptValidate::class);

        $items = [];
        foreach ((array) $data['items'] as $item) {
            $item = (array) $item;
            $this->validate($item, AdminAiSuggestionBatchAcceptItemValidate::class);
            $items[] = ['id' => (int) $item['id'], 'confirm_token' => (string) $item['confirm_token']];
        }

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->aiSuggestionService->batchAccept($items, (int) $data['expected_count'], (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
