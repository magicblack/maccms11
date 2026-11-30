<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin as AdminModel;
use app\common\service\schedule\CustomScheduleActionRegistry;
use app\common\service\schedule\CustomScheduleTaskService;
use app\common\util\ApiResponse;
use app\common\validate\CustomScheduleTaskBatchStatusValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台站长自定义定时任务 CRUD + 立即执行（docs/contracts/openapi.yaml
 * admin-custom-schedule-task 标签，阶段 19「自定义定时任务」设计文档
 * 第 9 节，权限点 `custom_schedule_task.read`/`.create`/`.update`/
 * `.delete`/`.run`）。只做「入参校验形状 → 调 Service → 出参」，业务
 * 逻辑全部在 `CustomScheduleTaskService`。
 */
final class CustomScheduleTask extends BaseController
{
    public function __construct(App $app, private readonly CustomScheduleTaskService $customScheduleTaskService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/custom-schedule-tasks`：分页列表，支持按 `status`/
     * `action_type` 过滤，未知查询键一律 422。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        foreach (array_keys($query) as $key) {
            if (!in_array($key, ['page', 'per_page', 'status', 'action_type'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $status = null;
        if (array_key_exists('status', $query)) {
            if (!in_array((string) $query['status'], ['0', '1'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $status = (int) $query['status'];
        }

        $actionType = null;
        if (array_key_exists('action_type', $query)) {
            $actionType = (string) $query['action_type'];
            if (!CustomScheduleActionRegistry::isKnown($actionType)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $result = $this->customScheduleTaskService->list($page, $perPage, $status, $actionType);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->customScheduleTaskService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        /** @var AdminModel $admin */
        $admin = $this->request->authUser;

        $result = $this->customScheduleTaskService->create($data, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->customScheduleTaskService->update($id, $data), (string) $this->request->traceId);
    }

    /**
     * `PUT /admin/custom-schedule-tasks/batch-status`：批量启停，权限点 `custom_schedule_task.update`。
     */
    public function batchStatus(): Response
    {
        $data = (array) $this->request->put();
        if (array_diff_key($data, ['ids' => true, 'status' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, CustomScheduleTaskBatchStatusValidate::class);

        $updated = $this->customScheduleTaskService->batchStatus(array_map('intval', (array) $data['ids']), (int) $data['status']);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->customScheduleTaskService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/custom-schedule-tasks/{id}/run`：立即执行（设计文档
     * 第 8 节），权限点 `custom_schedule_task.run`，独立于读/改。
     */
    public function run(int $id): Response
    {
        $result = $this->customScheduleTaskService->runNow($id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /admin/custom-schedule-action-types`：只读，返回
     * `CustomScheduleActionRegistry::all()` 的 `action_type`/`description`，
     * 供后台表单渲染"选动作类型"下拉。
     */
    public function actionTypes(): Response
    {
        return ApiResponse::ok(['items' => $this->customScheduleTaskService->actionTypes()], (string) $this->request->traceId);
    }
}
