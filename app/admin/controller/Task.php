<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\task\TaskService;
use app\common\util\ApiResponse;
use app\common\validate\TaskListValidate;
use app\common\validate\TaskWriteValidate;
use think\App;
use think\Response;

/**
 * 后台任务维护（docs/contracts/admin-points.md「任务」一节，阶段 11
 * 「会员变现」计划任务包 11B「签到 + 任务 + 里程碑」），权限点
 * `task.read`/`task.create`/`task.update`/`task.delete`。只做「校验形状
 * → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\task\TaskService`。
 */
final class Task extends BaseController
{
    public function __construct(App $app, private readonly TaskService $taskService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, TaskListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $filters = [];
        foreach (['status', 'type'] as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== '') {
                $filters[$key] = (int) $query[$key];
            }
        }
        if (array_key_exists('wd', $query)) {
            $filters['wd'] = (string) $query['wd'];
        }

        $result = $this->taskService->adminList($page, $perPage, $filters);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TaskWriteValidate::class);

        $task = $this->taskService->create($data);

        return ApiResponse::ok($task, (string) $this->request->traceId, 201);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->taskService->adminDetail($id), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, TaskWriteValidate::class);

        $task = $this->taskService->update($id, $data);

        return ApiResponse::ok($task, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->taskService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
