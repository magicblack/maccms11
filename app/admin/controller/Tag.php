<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\TagService;
use app\common\util\ApiResponse;
use app\common\validate\DictionaryDeleteValidate;
use app\common\validate\Pagination;
use app\common\validate\TagWriteValidate;
use think\App;
use think\Response;

/**
 * 后台标签字典维护（docs/contracts/openapi.yaml admin-tag 标签，
 * 阶段 1「配置入库」计划做法第 5 条）。
 */
final class Tag extends BaseController
{
    public function __construct(App $app, private readonly TagService $tagService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->tagService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, TagWriteValidate::class);

        $tag = $this->tagService->create((string) $data['name']);

        return ApiResponse::ok($tag, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = $this->request->put();
        $this->validate($data, TagWriteValidate::class);

        $tag = $this->tagService->update($id, (string) $data['name']);

        return ApiResponse::ok($tag, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = $this->request->delete();
        $this->validate($data, DictionaryDeleteValidate::class);

        $this->tagService->delete((array) $data['ids']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
