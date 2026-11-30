<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\TopicListFilter;
use app\common\service\TopicService;
use app\common\util\ApiResponse;
use app\common\validate\TopicIdsValidate;
use app\common\validate\TopicListValidate;
use think\App;
use think\Response;

/**
 * 后台专题管理（docs/contracts/openapi.yaml admin-topic 标签，阶段 4B
 * 「专题与网址导航后台」计划任务 4B-1）。
 *
 * 只做入参校验 → 调用 app\common\service\TopicService → ApiResponse，与
 * `app\admin\controller\Actor` 同一模式，业务规则全部在 `TopicService` 里做。
 */
final class Topic extends BaseController
{
    public function __construct(App $app, private readonly TopicService $topicService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, TopicListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        unset($query['page'], $query['per_page']);
        $filter = TopicListFilter::fromArray($query);

        $result = $this->topicService->list($filter, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->topicService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->topicService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->topicService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TopicIdsValidate::class);

        $count = $this->topicService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TopicIdsValidate::class);

        $count = $this->topicService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, TopicIdsValidate::class);

        $count = $this->topicService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->post();

        $result = $this->topicService->batch($data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
