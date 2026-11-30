<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\collect\CollectRunService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 采集运行（run）状态机端点（docs/contracts/openapi.yaml admin-collect
 * 标签，阶段 8「采集与数据交换」计划 8B，权限点 `collect.run`/`collect.read`）。
 * 启动/取消/续采改变状态，需要 `collect.run`；列表/详情只读，`collect.read`
 * 即可。业务规则全部在 `CollectRunService`。
 */
final class CollectRun extends BaseController
{
    public function __construct(App $app, private readonly CollectRunService $runService)
    {
        parent::__construct($app);
    }

    /**
     * 启动一次采集：`{"ac":"all|hours|ids","h":?,"ids":?,"start_page":?,"auto_bind":?}`，另可带按次参数 `t`/`wd`/`opt`/`filter`/`filter_from`/`sync_pic_opt`。
     */
    public function store(int $collectId): Response
    {
        // 后台手动「采集」入口默认先静默自动绑定（v10 一键采集）；显式传 `auto_bind:false` 可关闭。
        $data = array_merge(['auto_bind' => true], (array) $this->request->post());

        return ApiResponse::ok($this->runService->start($collectId, $data), (string) $this->request->traceId);
    }

    public function index(int $collectId): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->runService->list($collectId, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * 可续采的运行：每个资源站最近一个运行是 failed/cancelled 时列出，资源站列表页据此给续采入口。
     */
    public function resumable(): Response
    {
        return ApiResponse::ok(['items' => $this->runService->resumable()], (string) $this->request->traceId);
    }

    public function show(int $runId): Response
    {
        return ApiResponse::ok($this->runService->detail($runId), (string) $this->request->traceId);
    }

    public function cancel(int $runId): Response
    {
        return ApiResponse::ok($this->runService->cancel($runId), (string) $this->request->traceId);
    }

    public function resume(int $runId): Response
    {
        return ApiResponse::ok($this->runService->resume($runId), (string) $this->request->traceId);
    }
}
