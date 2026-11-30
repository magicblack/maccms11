<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\LiveListFilter;
use app\common\service\LiveService;
use app\common\util\ApiResponse;
use app\common\validate\LiveIdsValidate;
use app\common\validate\LiveListValidate;
use think\App;
use think\Response;

/**
 * 后台直播频道管理（docs/contracts/openapi.yaml admin-live 标签，阶段 4C
 * 「直播后台」计划任务 4C-2）。
 *
 * 只做入参校验 → 调用 app\common\service\LiveService → ApiResponse，与
 * `app\admin\controller\Website` 同一模式，业务规则全部在 `LiveService` 里
 * 做。`destroy()` 走 body `ids` 批量（与 actor/role/topic/website 一致，
 * 4C 计划裁定），不同于 `LiveCategory::destroy()` 的按路径单个删除。
 */
final class Live extends BaseController
{
    public function __construct(App $app, private readonly LiveService $liveService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, LiveListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        unset($query['page'], $query['per_page']);
        $filter = LiveListFilter::fromArray($query);

        $result = $this->liveService->list($filter, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->liveService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->liveService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->liveService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, LiveIdsValidate::class);

        $count = $this->liveService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->post();

        $result = $this->liveService->batch($data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
