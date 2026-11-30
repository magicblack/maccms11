<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\SiteImportExportService;
use app\common\service\SiteService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 后台站点属性管理（docs/contracts/openapi.yaml admin-site 标签，阶段
 * 18W「多站（站群）能力」计划任务包 18W-1「数据模型与基础 CRUD」）。
 * 字段级校验、便捷域名绑定、删除保护全在 `SiteService`（同 `Domain`
 * 控制器既定分工），本类只做入参编排。
 *
 * 列表只支持 `page`/`per_page`，出现登记之外的查询键一律 422（同
 * `Domain`/`Link`/`Points` 等既有列表端点写法）。请求识别、模板落地、
 * 地址发布页门闸、SEO 集成不在本批范围。
 *
 * 导入导出（阶段 18W-2「站点导入导出」）三个端点的文件解析、10 段文本
 * 格式、`mode=replace`\|`merge` 两种模式、字段校验、事务批量写入全在
 * `SiteImportExportService`，本类只做上传文件的形状校验（是否存在、
 * 扩展名、大小）与 `mode` 参数的取值（格式校验仍在 Service），见该
 * 类文档。
 */
final class Site extends BaseController
{
    /** v10 `Domain::import()` 的上传扩展名要求，本类原样沿用。 */
    private const IMPORT_ALLOWED_EXT = 'txt';

    public function __construct(
        App $app,
        private readonly SiteService $siteService,
        private readonly SiteImportExportService $siteImportExportService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($query, Pagination::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $result = $this->siteService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->siteService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $site = $this->siteService->create($data);

        return ApiResponse::ok($site, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $site = $this->siteService->update($id, $data);

        return ApiResponse::ok($site, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->siteService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        if (array_diff_key($data, ['status' => true]) !== [] || !array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $site = $this->siteService->updateStatus($id, $data['status']);

        return ApiResponse::ok($site, (string) $this->request->traceId);
    }

    public function importPreview(): Response
    {
        $result = $this->siteImportExportService->preview($this->readImportFile(), $this->resolveImportMode());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function import(): Response
    {
        $result = $this->siteImportExportService->import($this->readImportFile(), $this->resolveImportMode());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function export(): Response
    {
        $content = $this->siteImportExportService->export();

        return Response::create($content, 'html')->header([
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="mac_domains.txt"',
            'X-Trace-Id'          => (string) $this->request->traceId,
        ]);
    }

    /**
     * `mode` 是可选表单字段，默认 `replace`（照做 v10 整表覆盖语义，
     * 见 `SiteImportExportService` 类文档），格式是否合法（只能是
     * `replace`/`merge`）交给 Service 的 `assertValidMode()` 统一校验，
     * 本方法只负责把原始值取出来，不重复实现枚举白名单。
     */
    private function resolveImportMode(): string
    {
        $mode = $this->request->post('mode', SiteImportExportService::MODE_REPLACE);
        if (!is_string($mode)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $mode;
    }

    /**
     * 与 `Upload::store()` 同款「取文件 → 校验扩展名/大小」写法，但本
     * 端点不落对象存储，读完内容即弃（同 v10 `Domain::import()` 读完
     * `@unlink()` 临时文件，本类天然无状态——ThinkPHP 上传临时文件本来
     * 就在系统临时目录，请求结束后由框架/系统清理，不需要本类手动删）。
     */
    private function readImportFile(): string
    {
        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (strtolower((string) $file->extension()) !== self::IMPORT_ALLOWED_EXT) {
            throw new ApiException(ErrorCode::UploadExtForbidden);
        }

        if ($file->getSize() > SiteImportExportService::MAX_FILE_SIZE) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $content;
    }
}
