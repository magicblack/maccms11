<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\search\MeiliAdminService;
use app\common\service\search\MeiliReindexService;
use app\common\util\ApiResponse;
use app\common\validate\MeiliOrphanIndexesValidate;
use app\common\validate\MeiliReindexValidate;
use think\App;
use think\Response;

/**
 * 后台 Meilisearch 索引运维（阶段 5D-3「后台管理与自检」计划，
 * `docs/contracts/openapi.yaml` admin-meili 标签）：查看连通性/索引状态、
 * 触发全量重建、清空索引、列出与清理孤儿索引。
 *
 * `GET/PUT /admin/config/meili`（运维开关参数读写）不在本类——那两个端点
 * 5D-0 起已经复用既有 `Config` 控制器与 `config.read`/`config.update`
 * 权限点；本类只管「对 Meili 实例真正发起操作」这一层，用独立权限点
 * `meili.read`/`meili.manage`（配置读写与索引运维是两类不同风险的操作，
 * 不合并复用 `config.*`）。
 *
 * 只做入参校验 → 调用 `MeiliAdminService` → 出参（规范新铁律 2）。
 */
final class Meili extends BaseController
{
    public function __construct(App $app, private readonly MeiliAdminService $meiliAdminService)
    {
        parent::__construct($app);
    }

    public function status(): Response
    {
        return ApiResponse::ok($this->meiliAdminService->status(), (string) $this->request->traceId);
    }

    public function reindex(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, MeiliReindexValidate::class);

        $batchSize = array_key_exists('batch_size', $data) ? (int) $data['batch_size'] : MeiliReindexService::DEFAULT_BATCH_SIZE;

        return ApiResponse::ok($this->meiliAdminService->reindex($batchSize), (string) $this->request->traceId);
    }

    /**
     * ：`GET /admin/meili/selfcheck?wd=`（v10 `Meilisearch::selfcheck()`）。`wd` 只用作示例词，截到 100 字。
     */
    public function selfcheck(): Response
    {
        $wd = $this->request->get('wd', '');

        return ApiResponse::ok($this->meiliAdminService->selfcheck(is_string($wd) ? mb_substr($wd, 0, 100) : ''), (string) $this->request->traceId);
    }

    /**
     * ：`POST /admin/meili/setup`（v10 `Meilisearch::setup()`）：建索引、下发 settings 并校验，不清空不重灌。
     */
    public function setup(): Response
    {
        return ApiResponse::ok($this->meiliAdminService->setup(), (string) $this->request->traceId);
    }

    public function clear(): Response
    {
        return ApiResponse::ok($this->meiliAdminService->clear(), (string) $this->request->traceId);
    }

    public function orphanIndexes(): Response
    {
        return ApiResponse::ok(['items' => $this->meiliAdminService->listOrphanIndexes()], (string) $this->request->traceId);
    }

    public function destroyOrphanIndexes(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, MeiliOrphanIndexesValidate::class);

        $result = $this->meiliAdminService->deleteOrphanIndexes(array_map('strval', (array) $data['uids']));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
