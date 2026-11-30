<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin as AdminModel;
use app\common\service\seo\SeoPushService;
use app\common\util\ApiResponse;
use app\common\validate\AdminSeoPushBatchValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台 SEO 推送（`docs/contracts/admin-seo-push.md`，阶段 13「系统设置与
 * 外部整合」计划任务包 13E，v11 取舍 9；`batch` 为阶段 18「部署编排」
 * 计划任务包 18S 前端缺口 #15 新增）：登记推送任务、查详情、查历史与
 * 当天配额用量。业务逻辑全部在 `app\common\service\seo\SeoPushService`，
 * 本控制器只做「校验形状 → 调用 Service → 出参」。
 *
 * 权限点：`seo_push.create`（登记任务，`batch` 复用同一权限点——同一动作
 * 族"登记推送任务"，不新增单独权限点）、`seo_push.read`（详情/历史）。
 */
final class SeoPush extends BaseController
{
    public function __construct(App $app, private readonly SeoPushService $seoPushService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /admin/seo-push`：登记一次推送任务，真正的出站推送在队列
     * `seo.push` 里异步执行。配额耗尽时返回 429（`too_many_requests`）。
     */
    public function store(): Response
    {
        $data = (array) $this->request->post();

        /** @var AdminModel $admin */
        $admin = $this->request->authUser;

        $result = $this->seoPushService->register($data, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `POST /admin/seo-push/batch`：按模块批量登记推送任务，按当日剩余
     * 配额截断——配额用完后剩余的计入 `skipped`，不报错（不同于单条
     * `store()` 的"配额耗尽即 429"）。
     */
    public function batch(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminSeoPushBatchValidate::class);

        /** @var AdminModel $admin */
        $admin = $this->request->authUser;

        $result = $this->seoPushService->registerBatch($data, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/seo-push/{id}`：任务详情。
     */
    public function show(int $id): Response
    {
        return ApiResponse::ok($this->seoPushService->detail($id), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/seo-push`：历史分页 + 当天配额用量（`data.quota`）。
     * 支持按 `status`/`endpoint` 过滤，未知查询键一律 422。
     */
    public function index(): Response
    {
        $query   = $this->request->get();
        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->seoPushService->list($query, $page, $perPage);

        $totalPages = $perPage > 0 ? (int) ceil($result['total'] / $perPage) : 0;

        return ApiResponse::ok([
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => $totalPages,
            ],
            'quota' => $result['quota'],
        ], (string) $this->request->traceId);
    }
}
