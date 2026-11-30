<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\DownloaderService;
use app\common\util\ApiResponse;
use app\common\validate\CodeListDeleteValidate;
use app\common\validate\CodeSortListValidate;
use app\common\validate\DownloaderBatchValidate;
use app\common\validate\DownloaderImportValidate;
use app\common\validate\DownloaderWriteValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台下载器字典维护（docs/contracts/openapi.yaml admin-downloader 标签，
 * 阶段 2A「播放器／播放服务器／下载器」计划）。
 */
final class Downloader extends BaseController
{
    public function __construct(App $app, private readonly DownloaderService $downloaderService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->downloaderService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(string $code): Response
    {
        $data = $this->downloaderService->show($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, DownloaderWriteValidate::class);

        $downloader = $this->downloaderService->create($data);

        return ApiResponse::ok($downloader, (string) $this->request->traceId);
    }

    public function update(string $code): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, DownloaderWriteValidate::class);

        $downloader = $this->downloaderService->update($code, $data);

        return ApiResponse::ok($downloader, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, CodeListDeleteValidate::class);

        $this->downloaderService->delete((array) $data['codes']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, DownloaderBatchValidate::class);

        $updated = $this->downloaderService->batch((array) $data['codes'], $data);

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

        $data = $format === 'v10' ? $this->downloaderService->exportV10($code) : $this->downloaderService->export($code);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    /**
     * 逐条排序一次提交。
     */
    public function sorts(): Response
    {
        $data = (array) $this->request->patch();
        $this->validate($data, CodeSortListValidate::class);

        return ApiResponse::ok(['updated' => $this->downloaderService->updateSorts($data['items'])], (string) $this->request->traceId);
    }

    /**
     * 批量删除、跳过被引用与不存在的；`DELETE` 整批拒绝的契约不变。
     */
    public function batchDelete(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CodeListDeleteValidate::class);

        return ApiResponse::ok($this->downloaderService->deleteSkipping($data['codes']), (string) $this->request->traceId);
    }

    public function import(): Response
    {
        $data = $this->downloaderService->resolveImportPayload((array) $this->request->post());
        $this->validate($data, DownloaderImportValidate::class);

        $downloader = $this->downloaderService->import($data);

        return ApiResponse::ok($downloader, (string) $this->request->traceId);
    }
}
