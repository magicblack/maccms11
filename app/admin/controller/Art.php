<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\concerns\DispatchesContentBatch;
use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ArtListFilter;
use app\common\service\ArtService;
use app\common\service\bulkio\BulkContentIoService;
use app\common\service\contentbatch\ContentTagGenerateService;
use app\common\util\ApiResponse;
use app\common\util\BulkIoAudit;
use app\common\validate\ArtIdsValidate;
use app\common\validate\ArtListValidate;
use app\common\validate\ContentDedupeValidate;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 后台文章/小说核心管理（docs/contracts/openapi.yaml admin-art 标签，
 * 阶段 3A「文章核心」计划）。
 *
 * 只做入参校验 → 调用 app\common\service\ArtService → ApiResponse，与
 * `app\admin\controller\Vod` 同一模式（未知键/`null`/类型混入/上限一律在
 * `ArtService` 里做）。art 没有审核/定时发布，没有 `replaceFlag()`。
 */
final class Art extends BaseController
{
    use DispatchesContentBatch;

    public function __construct(App $app, private readonly ArtService $artService, private readonly BulkContentIoService $bulkIoService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, ArtListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $order   = (string) ($query['order'] ?? 'updated_at');
        $repeat  = ($query['repeat'] ?? '0') === '1';

        unset($query['page'], $query['per_page'], $query['order'], $query['repeat']);
        $filter = ArtListFilter::fromArray($query);

        $result = $this->artService->list($filter, $page, $perPage, $order, $repeat);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->artService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->artService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->artService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ArtIdsValidate::class);

        $count = $this->artService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ArtIdsValidate::class);

        $count = $this->artService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, ArtIdsValidate::class);

        $count = $this->artService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    /**
     * 文章批量操作（阶段 3A「文章核心」计划）。路由只挂了 `art.update`
     * 权限，`delete` 操作额外要求 `art.delete`——按请求体动态判定，同
     * `Vod::batch()`。
     */
    public function batch(): Response
    {
        // ：filter 模式登记后台任务（返回任务详情），ids 模式同步执行。
        return $this->dispatchContentBatch('art', 'art', fn (array $data): array => $this->artService->batch($data));
    }

    /**
     * `GET /admin/arts/batch-tasks/{id}`：按筛选批量任务的进度。
     */
    public function batchTask(int $id): Response
    {
        return $this->contentBatchTask('art', $id);
    }

    /**
     * `POST /admin/arts/generate-tags`：`{ids}` 逐条云服务生成并覆盖标签。
     */
    public function generateTags(): Response
    {
        $result = app(ContentTagGenerateService::class)->generate(2, $this->request->post('ids'));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/arts/export`：与列表同一套筛选，另接受 `max`（1~10000，默认 5000）与
     * `format`（`csv|xlsx`，默认 `csv`）。独立权限点 `art.export`。导出是读取大量数据的动作，显式写一条 `admin_audit`（不含数据内容）。
     */
    public function export(): Response
    {
        $result = $this->bulkIoService->export('art', (array) $this->request->get());

        $response = Response::create($result['content'], 'html')->header([
            'Content-Type'        => $result['mime'],
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
            'X-Trace-Id'          => (string) $this->request->traceId,
        ]);

        BulkIoAudit::record($this->request, $response);

        return $response;
    }

    /**
     * `POST /admin/arts/import`：`multipart/form-data` 字段 `file`（csv / txt / xlsx，≤ 20 MB）。
     * 独立权限点 `art.import`；写入走内容 Service，不再叠加 `art.create / update`。
     */
    public function import(): Response
    {
        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->bulkIoService->importFile('art', $file->getPathname(), (string) $file->getOriginalName(), (int) $file->getSize());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/arts/dedupe`：`{retain?: "min"|"max"}`，
     * 缺省 `min`。权限点 `art.delete`（路由层），按未回收行里同名的一组只留一条，其余物理删除。
     */
    public function dedupe(): Response
    {
        $data = (array) $this->request->post();

        if (array_diff_key($data, ['retain' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, ContentDedupeValidate::class);

        $deleted = $this->artService->deleteDuplicates((string) ($data['retain'] ?? 'min'));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
