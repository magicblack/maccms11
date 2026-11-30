<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\ActorListFilter;
use app\common\service\ActorService;
use app\common\util\ApiResponse;
use app\common\validate\ActorIdsValidate;
use app\common\validate\ActorListValidate;
use think\App;
use think\Response;

/**
 * 后台演员管理（docs/contracts/openapi.yaml admin-actor 标签，阶段 4A
 * 「演员与角色后台」计划任务 4A-1）。
 *
 * 只做入参校验 → 调用 app\common\service\ActorService → ApiResponse，与
 * `app\admin\controller\Art` 同一模式，业务规则全部在 `ActorService` 里做。
 */
final class Actor extends BaseController
{
    public function __construct(App $app, private readonly ActorService $actorService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, ActorListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        unset($query['page'], $query['per_page']);
        $filter = ActorListFilter::fromArray($query);

        $result = $this->actorService->list($filter, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->actorService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->actorService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->actorService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ActorIdsValidate::class);

        $count = $this->actorService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ActorIdsValidate::class);

        $count = $this->actorService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, ActorIdsValidate::class);

        $count = $this->actorService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->post();

        $result = $this->actorService->batch($data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
