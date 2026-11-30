<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\concerns\DispatchesContentBatch;
use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\bulkio\BulkContentIoService;
use app\common\service\contentbatch\ContentTagGenerateService;
use app\common\service\VodListFilter;
use app\common\service\VodService;
use app\common\util\ApiResponse;
use app\common\util\BulkIoAudit;
use app\common\validate\ContentDedupeValidate;
use app\common\validate\VodIdsValidate;
use app\common\validate\VodListValidate;
use app\common\validate\VodPosterListValidate;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 后台影片核心管理（docs/contracts/openapi.yaml admin-vod 标签，阶段 2B
 * 「影片核心」计划）。
 *
 * 只做入参校验 → 调用 app\common\service\VodService → ApiResponse。
 * `store`/`update` 请求体形状随字段众多、多层嵌套（拆分播放/下载线路、
 * 演员、剧情、标签、扩展分类、i18n），走静态 Validate 类要为每个字段各写
 * 一份、与 Service 内已有的严格校验重复维护两份规则（同 `Config::update()`
 * 的既定做法，见该控制器文档注释），未知键/`null`/类型混入/上限一律在
 * `VodService` 里做。
 */
final class Vod extends BaseController
{
    use DispatchesContentBatch;

    public function __construct(App $app, private readonly VodService $vodService, private readonly BulkContentIoService $bulkIoService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, VodListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $order   = (string) ($query['order'] ?? 'updated_at');
        $repeat  = ($query['repeat'] ?? '0') === '1';

        unset($query['page'], $query['per_page'], $query['order'], $query['repeat']);
        $filter = VodListFilter::fromArray($query);

        $result = $this->vodService->list($filter, $page, $perPage, $order, $repeat);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/vods/posters`：分页结构外附 `recommended_count`。
     */
    public function posters(): Response
    {
        $query = $this->request->get();
        $this->validate($query, VodPosterListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 40);
        $result  = $this->vodService->posters((string) ($query['filter'] ?? 'all'), $page, $perPage);

        return ApiResponse::ok([
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => (int) ceil($result['total'] / $perPage),
            ],
            'recommended_count' => $result['recommended_count'],
        ], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->vodService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->vodService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->vodService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, VodIdsValidate::class);

        // 独立审核 QA 修复 P0：响应键统一为 `updated`，与契约及项目内其它
        // 批量状态切换端点（Type/Player/PlayServer/Downloader）既有约定一致，
        // 此前用的 `recycled`/`restored` 是本控制器偏离约定的笔误。
        $count = $this->vodService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, VodIdsValidate::class);

        $count = $this->vodService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, VodIdsValidate::class);

        $count = $this->vodService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    /**
     * 影片批量操作（阶段 2C「影片后台列表筛选与批量操作」计划）。路由只挂了
     * `vod.update` 权限，`delete` 操作额外要求 `vod.delete`——按请求体动态
     * 判定，不能只靠一个中间件放行（计划做法第 2 条「权限」）。
     */
    public function batch(): Response
    {
        // ：filter 模式登记后台任务（返回任务详情），ids 模式同步执行。
        return $this->dispatchContentBatch('vod', 'vod', fn (array $data): array => $this->vodService->batch($data));
    }

    /**
     * `GET /admin/vods/batch-tasks/{id}`：按筛选批量任务的进度。
     */
    public function batchTask(int $id): Response
    {
        return $this->contentBatchTask('vod', $id);
    }

    /**
     * `POST /admin/vods/generate-tags`：`{ids}` 逐条云服务生成并覆盖标签。
     */
    public function generateTags(): Response
    {
        $result = app(ContentTagGenerateService::class)->generate(1, $this->request->post('ids'));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function replaceFlag(): Response
    {
        $data = (array) $this->request->post();

        $result = $this->vodService->replaceFlag($data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/vods/export`：与列表同一套筛选，另接受 `max`（1~10000，默认 5000）与
     * `format`（`csv|xlsx`，默认 `csv`）。独立权限点 `vod.export`。导出是读取大量数据的动作，显式写一条 `admin_audit`（不含数据内容）。
     */
    public function export(): Response
    {
        $result = $this->bulkIoService->export('vod', (array) $this->request->get());

        $response = Response::create($result['content'], 'html')->header([
            'Content-Type'        => $result['mime'],
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
            'X-Trace-Id'          => (string) $this->request->traceId,
        ]);

        BulkIoAudit::record($this->request, $response);

        return $response;
    }

    /**
     * `POST /admin/vods/import`：`multipart/form-data` 字段 `file`（csv / txt / xlsx，≤ 20 MB）。
     * 独立权限点 `vod.import`；写入走内容 Service，不再叠加 `vod.create / update`。
     */
    public function import(): Response
    {
        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->bulkIoService->importFile('vod', $file->getPathname(), (string) $file->getOriginalName(), (int) $file->getSize());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/vods/dedupe`：`{retain?: "min"|"max"}`，
     * 缺省 `min`。权限点 `vod.delete`（路由层），按未回收行里同名的一组只留一条，其余物理删除。
     */
    public function dedupe(): Response
    {
        $data = (array) $this->request->post();

        if (array_diff_key($data, ['retain' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, ContentDedupeValidate::class);

        $deleted = $this->vodService->deleteDuplicates((string) ($data['retain'] ?? 'min'));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
