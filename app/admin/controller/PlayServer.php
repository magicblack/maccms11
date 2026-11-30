<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\PlayServerService;
use app\common\util\ApiResponse;
use app\common\validate\CodeListDeleteValidate;
use app\common\validate\CodeSortListValidate;
use app\common\validate\Pagination;
use app\common\validate\PlayServerBatchValidate;
use app\common\validate\PlayServerImportValidate;
use app\common\validate\PlayServerWriteValidate;
use think\App;
use think\Response;

/**
 * 后台播放服务器字典维护（docs/contracts/openapi.yaml admin-play-server 标签，
 * 阶段 2A「播放器／播放服务器／下载器」计划）。
 */
final class PlayServer extends BaseController
{
    public function __construct(App $app, private readonly PlayServerService $playServerService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->playServerService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(string $code): Response
    {
        $data = $this->playServerService->show($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, PlayServerWriteValidate::class);

        $server = $this->playServerService->create($data);

        return ApiResponse::ok($server, (string) $this->request->traceId);
    }

    public function update(string $code): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, PlayServerWriteValidate::class);

        $server = $this->playServerService->update($code, $data);

        return ApiResponse::ok($server, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, CodeListDeleteValidate::class);

        $this->playServerService->delete((array) $data['codes']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, PlayServerBatchValidate::class);

        $updated = $this->playServerService->batch((array) $data['codes'], $data);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    /**
     * `format=v10`：v10 后台导出格式 `{content, filename}`；不带或 `format=v11` 保持原生 JSON。
     */
    public function export(string $code): Response
    {
        $format = $this->request->get('format', 'v11');
        if (!in_array($format, ['v10', 'v11'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $data = $format === 'v10' ? $this->playServerService->exportV10($code) : $this->playServerService->export($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /**
     * 逐条排序一次提交。
     */
    public function sorts(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, CodeSortListValidate::class);

        return ApiResponse::ok(['updated' => $this->playServerService->updateSorts($data['items'])], (string) $this->request->traceId);
    }

    /**
     * 批量删除、跳过被引用与不存在的；`DELETE` 整批拒绝的契约不变。
     */
    public function batchDelete(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CodeListDeleteValidate::class);

        return ApiResponse::ok($this->playServerService->deleteSkipping($data['codes']), (string) $this->request->traceId);
    }

    public function import(): Response
    {
        $data = $this->playServerService->resolveImportPayload((array) $this->request->post());
        $this->validate($data, PlayServerImportValidate::class);

        $server = $this->playServerService->import($data);

        return ApiResponse::ok($server, (string) $this->request->traceId);
    }
}
