<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\webpush\PushQueueService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use app\common\validate\PushQueueCreateValidate;
use think\App;
use think\Response;

/**
 * 后台 Web Push 批次管理（docs/contracts/openapi.yaml admin-push 标签，
 * 阶段 10「通知体系」计划任务包 10D），权限点 `push.read`/`push.create`。
 * 只做「校验形状 → 调用 Service → 出参」，实际投递由
 * `php think push:dispatch-due` + `app\common\job\Notify\PushJob` 异步完成，
 * 本控制器不发起任何网络调用。
 */
final class PushQueue extends BaseController
{
    public function __construct(App $app, private readonly PushQueueService $pushQueueService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->pushQueueService->adminList(['page' => $page, 'per_page' => $perPage]);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, PushQueueCreateValidate::class);

        $id = $this->pushQueueService->adminCreate($data);

        return ApiResponse::ok(['id' => $id], (string) $this->request->traceId, 201);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->pushQueueService->adminShow($id), (string) $this->request->traceId);
    }
}
