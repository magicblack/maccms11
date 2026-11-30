<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\upload\AnnexBrowseService;
use app\common\service\upload\AnnexService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAnnexBatchDeleteValidate;
use app\common\validate\AdminAnnexListValidate;
use think\App;
use think\Response;

/**
 * 附件台账只读列表/详情/手动删除（阶段 13「系统设置与外部整合」计划
 * 任务包 13A，v11 取舍 5）。孤儿清理走 `annex:prune` 命令，不在这里做，
 * 见 `app\common\service\upload\AnnexService::prune()`。
 *
 *  照 v10 `admin/controller/Annex.php`：列表加 `keyword`/`type`，按目录浏览（`files`），
 * 按 ID 或路径批量删除（`batchDelete`），有真实引用时带 `force` 才删。
 */
final class Annex extends BaseController
{
    /** @var array<string, bool> */
    private const LIST_ALLOWED_KEYS = ['mid' => true, 'rid' => true, 'ext' => true, 'referenced' => true, 'keyword' => true, 'type' => true, 'page' => true, 'per_page' => true];

    public function __construct(
        App $app,
        private readonly AnnexService $annexService,
        private readonly AnnexBrowseService $browseService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, self::LIST_ALLOWED_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (['ext', 'keyword', 'type'] as $key) {
            if (array_key_exists($key, $query) && !is_string($query[$key])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $this->validate($query, AdminAnnexListValidate::class);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $filters = [];
        foreach (['mid', 'rid'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (int) $query[$key];
            }
        }

        if (array_key_exists('ext', $query)) {
            $filters['ext'] = (string) $query['ext'];
        }

        if (array_key_exists('referenced', $query)) {
            $filters['referenced'] = (string) $query['referenced'] === '1';
        }

        foreach (['keyword', 'type'] as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = (string) $query[$key];
            }
        }

        $result = $this->annexService->adminList($filters, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $annex = $this->annexService->findOrFail($id);

        return ApiResponse::ok($annex, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, ['force' => true]) !== [] || (array_key_exists('force', $query) && !in_array($query['force'], ['0', '1'], true))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->annexService->delete($id, ($query['force'] ?? '0') === '1');

        return ApiResponse::ok(['id' => $id], (string) $this->request->traceId);
    }

    public function batchDelete(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff_key($data, ['ids' => true, 'paths' => true, 'force' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, AdminAnnexBatchDeleteValidate::class);
        $count = count((array) ($data['ids'] ?? [])) + count((array) ($data['paths'] ?? []));
        if ($count < 1 || $count > AnnexService::BATCH_DELETE_MAX) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids   = array_map('intval', array_values((array) ($data['ids'] ?? [])));
        $paths = array_map('strval', array_values((array) ($data['paths'] ?? [])));

        return ApiResponse::ok($this->annexService->batchDelete($ids, $paths, (bool) ($data['force'] ?? false)), (string) $this->request->traceId);
    }

    public function files(): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, ['path' => true]) !== [] || (array_key_exists('path', $query) && !is_string($query['path']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->browseService->list((string) ($query['path'] ?? '')), (string) $this->request->traceId);
    }
}
