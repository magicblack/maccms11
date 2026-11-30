<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\LiveCategoryService;
use app\common\util\ApiResponse;
use app\common\validate\LiveCategoryListValidate;
use think\App;
use think\Response;

/**
 * 后台直播分类管理（docs/contracts/openapi.yaml admin-live-category 标签，
 * 阶段 4C「直播后台」计划任务 4C-1）。
 *
 * 只做入参校验 → 调用 app\common\service\LiveCategoryService → ApiResponse，
 * 与 `app\admin\controller\Website` 同一模式，业务规则全部在 Service 里做。
 * `destroy()` 按路径单个删除（不是 Website 那种 body `ids` 批量）；分类下的频道移到无分类
 * （`cate_id=0`， 照 v10），响应带移动的频道数 `moved`。
 */
final class LiveCategory extends BaseController
{
    public function __construct(App $app, private readonly LiveCategoryService $liveCategoryService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, LiveCategoryListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $result = $this->liveCategoryService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->liveCategoryService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->liveCategoryService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->liveCategoryService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $moved = $this->liveCategoryService->delete($id);

        return ApiResponse::ok(['moved' => $moved], (string) $this->request->traceId);
    }
}
