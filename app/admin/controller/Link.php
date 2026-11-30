<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\LinkBackCheckService;
use app\common\service\LinkService;
use app\common\util\ApiResponse;
use app\common\validate\LinkBatchUpdateValidate;
use app\common\validate\LinkCheckBackLinkValidate;
use app\common\validate\LinkIdsValidate;
use app\common\validate\LinkListValidate;
use think\App;
use think\Response;

/**
 * 后台友情链接管理（docs/contracts/openapi.yaml admin-link 标签，
 * docs/contracts/admin-links.md，阶段 12「后台管理全集」计划任务包
 * 12C）。字段少且都是标量，未知键/类型/长度校验放在 `LinkService`（与
 * `VodAuditRule` 控制器同一分工）。排序与启用禁用通过普通 `PUT` 局部字段
 * 更新完成，不单独开端点。
 */
final class Link extends BaseController
{
    public function __construct(App $app, private readonly LinkService $linkService, private readonly LinkBackCheckService $backCheckService)
    {
        parent::__construct($app);
    }

    /**
     * 阶段 18R「列表筛选参数与批量操作」计划新增 `status`/`wd` 筛选。
     */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, LinkListValidate::class);

        $allowedKeys = ['status' => true, 'wd' => true, 'page' => true, 'per_page' => true];
        if (array_diff_key($query, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        unset($query['page'], $query['per_page']);

        $result = $this->linkService->list($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->linkService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $link = $this->linkService->create($data);

        return ApiResponse::ok($link, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $link = $this->linkService->update($id, $data);

        return ApiResponse::ok($link, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->linkService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/links`（阶段 18R「列表筛选参数与批量操作」计划 #20
     * 节）：批量物理删除，业务规则全部在 `LinkService::deleteMany()`。
     */
    public function destroyBatch(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, LinkIdsValidate::class);

        if (array_diff_key($data, ['ids' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $deleted = $this->linkService->deleteMany(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }

    /**
     * `PUT /admin/links/batch`（阶段 19W「后台运营补齐（二）」计划）：
     * 批量整行编辑，每项走与单条更新完全相同的字段校验，业务规则全部在
     * `LinkService::updateMany()`。
     */
    public function updateBatch(): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, LinkBatchUpdateValidate::class);

        if (array_diff_key($data, ['items' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $updated = $this->linkService->updateMany((array) $data['items']);

        return ApiResponse::ok(['updated' => $updated], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/links/check-back-link`：`{url}`，权限 `link.update`
     * （路由层）。抓对方页面看是否含本站地址，返回 `{normal, site_url, wap_url, error}`。
     */
    public function checkBackLink(): Response
    {
        $data = (array) $this->request->post();

        if (array_diff_key($data, ['url' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, LinkCheckBackLinkValidate::class);

        $result = $this->backCheckService->check((string) $data['url']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
