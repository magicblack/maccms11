<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\cj\CjContentFetcher;
use app\common\service\cj\CjContentService;
use app\common\service\cj\CjExtractionException;
use app\common\service\cj\CjNodeService;
use app\common\service\cj\CjUrlListFetcher;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\util\ApiResponse;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use app\common\validate\Pagination;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 后台自定义规则采集节点（docs/contracts/openapi.yaml admin-cj 标签，
 * 阶段 8「采集与数据交换」计划 8D，权限点 `cj.read`/`cj.create`/
 * `cj.update`/`cj.delete`/`cj.run`）。暂存内容查看/删除见
 * `app\admin\controller\CjContent`。只做入参校验形状 → 调用 Service →
 * 出参，业务规则全部在 `CjNodeService`/`CjContentService`/
 * `CjUrlListFetcher`/`CjContentFetcher`。
 */
final class Cj extends BaseController
{
    use ConcernsStrictIntegers;

    public function __construct(
        App $app,
        private readonly CjNodeService $nodeService,
        private readonly CjContentService $contentService,
        private readonly CjUrlListFetcher $urlListFetcher,
        private readonly CjContentFetcher $contentFetcher,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->nodeService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->nodeService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        return ApiResponse::ok($this->nodeService->create($data), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/cj-nodes/:id/export`：返回可导入的规则文档，权限 `cj.read`。
     */
    public function export(int $id): Response
    {
        return ApiResponse::ok($this->nodeService->export($id), (string) $this->request->traceId);
    }

    /**
     * `POST /admin/cj-nodes/import`：body 是导出的规则文档，总是新建节点，
     * 权限 `cj.create`。：也可 `multipart/form-data` 上传字段 `file`（v10 导出的 `.txt` 或 v11 导出的 JSON，≤ 10240000 字节）。
     */
    public function import(): Response
    {
        $file = $this->request->file('file');
        if ($file instanceof UploadedFile) {
            if ((int) $file->getSize() > CjNodeService::IMPORT_MAX_BYTES) {
                throw new ApiException(ErrorCode::ValidationFailed, lang('cj.import_too_large'));
            }

            return ApiResponse::ok($this->nodeService->importFile((string) file_get_contents($file->getPathname())), (string) $this->request->traceId);
        }

        $data = (array) $this->request->post();

        return ApiResponse::ok($this->nodeService->import($data), (string) $this->request->traceId);
    }

    /**
     * `POST /admin/cj-nodes/preview-url-list`：用请求里未保存的规则离线生成全部列表页 URL，
     * 不发网络请求，权限 `cj.read`。
     */
    public function previewUrlList(): Response
    {
        $items = $this->nodeService->previewListPageUrls((array) $this->request->post());

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        return ApiResponse::ok($this->nodeService->update($id, $data), (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->nodeService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * 规则测试·预览列表页：给一个列表页 URL，返回按当前节点规则抽取到的
     * 详情页链接（不落库、不消耗 `cj_history` 去重名额）。
     */
    public function testUrlList(int $id): Response
    {
        $node = $this->nodeService->findRaw($id);
        $url  = $this->assertPreviewUrl();

        $items = $this->fetchFromSource(fn () => $this->urlListFetcher->fetch($node, $url));

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /**
     * 规则测试·预览详情字段：给一个详情页 URL，返回按当前节点规则抽取到的
     * 标题/分类/正文/自定义字段（同样不落库）。
     */
    public function testDetail(int $id): Response
    {
        $node = $this->nodeService->findRaw($id);
        $url  = $this->assertPreviewUrl();

        $result = $this->fetchFromSource(fn () => $this->contentFetcher->fetch($node, $url));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 阶段一「取链接」：按节点配置一次性投递全部列表页任务。
     */
    public function fetchUrls(int $id): Response
    {
        $queued = $this->contentService->startUrlFetch($id);

        return ApiResponse::ok(['queued' => $queued], (string) $this->request->traceId);
    }

    /**
     * 阶段二「取内容」：`{"limit": ?}`，缺省不限（本节点当前全部待抓行）。
     */
    public function fetchContent(int $id): Response
    {
        $data  = (array) $this->request->post();
        $limit = null;
        if (array_key_exists('limit', $data)) {
            if (!$this->strictPosInt($data['limit'])) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
            $limit = (int) $data['limit'];
        }

        $queued = $this->contentService->startContentFetch($id, $limit);

        return ApiResponse::ok(['queued' => $queued], (string) $this->request->traceId);
    }

    /**
     * 阶段三「发布」（手动入库选中项）：`{"ids": [1,2,3]}`；：`{"all": true}` 入库该节点全部待发布行。
     */
    public function publish(int $id): Response
    {
        $data = (array) $this->request->post();
        if (array_key_exists('all', $data)) {
            if ($data['all'] !== true || array_key_exists('ids', $data)) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }

            return ApiResponse::ok(['queued' => $this->contentService->startPublishAll($id)], (string) $this->request->traceId);
        }
        $ids = $data['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === []) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }
        foreach ($ids as $one) {
            if (!$this->strictPosInt($one)) {
                return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
            }
        }

        $queued = $this->contentService->startPublish($id, array_map('intval', $ids));

        return ApiResponse::ok(['queued' => $queued], (string) $this->request->traceId);
    }

    private function assertPreviewUrl(): string
    {
        $data = (array) $this->request->post();
        $url  = $data['url'] ?? null;
        if (!is_string($url) || trim($url) === '' || filter_var($url, FILTER_VALIDATE_URL) === false
                             || !UrlSchemeGuard::isAllowedScheme($url, UrlSchemeGuard::GENERIC_URL_SCHEMES)
                             || !preg_match('#^https?://#i', $url)
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $url;
    }

    /**
     * 规则测试两个端点共用的异常映射：出站拦截、网络层错误、响应体超限、
     * 规则抽取失败，统一映射到 `cj_source_unreachable`（502），与 8B
     * `Collect::fetchFromSource()` 同一设计——不区分具体原因，避免把内网
     * 探测细节暴露给调用方。
     *
     * @template T
     *
     * @param callable(): T $fetch
     *
     * @return T
     */
    private function fetchFromSource(callable $fetch): mixed
    {
        try {
            return $fetch();
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CjExtractionException $e) {
            throw new ApiException(ErrorCode::CjSourceUnreachable, $e->getMessage());
        }
    }
}
