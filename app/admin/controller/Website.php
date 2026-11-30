<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\concerns\DispatchesContentBatch;
use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\LinkBackCheckService;
use app\common\service\WebsiteListFilter;
use app\common\service\WebsiteService;
use app\common\util\ApiResponse;
use app\common\validate\LinkCheckBackLinkValidate;
use app\common\validate\WebsiteIdsValidate;
use app\common\validate\WebsiteListValidate;
use think\App;
use think\Response;

/**
 * 后台网址导航管理（docs/contracts/openapi.yaml admin-website 标签，阶段 4B
 * 「专题与网址导航后台」计划任务 4B-2）。
 *
 * 只做入参校验 → 调用 app\common\service\WebsiteService → ApiResponse，与
 * `app\admin\controller\Actor` 同一模式，业务规则全部在 `WebsiteService` 里做。
 */
final class Website extends BaseController
{
    use DispatchesContentBatch;

    public function __construct(
        App $app,
        private readonly WebsiteService $websiteService,
        private readonly LinkBackCheckService $backCheckService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, WebsiteListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $order   = (string) ($query['order'] ?? 'updated_at');
        $repeat  = ($query['repeat'] ?? '0') === '1';

        unset($query['page'], $query['per_page'], $query['order'], $query['repeat']);
        $filter = WebsiteListFilter::fromArray($query);

        $result = $this->websiteService->list($filter, $page, $perPage, $order, $repeat);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->websiteService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $detail = $this->websiteService->create($data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $detail = $this->websiteService->update($id, $data);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function recycle(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, WebsiteIdsValidate::class);

        $count = $this->websiteService->recycle(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function restore(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, WebsiteIdsValidate::class);

        $count = $this->websiteService->restore(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, WebsiteIdsValidate::class);

        $count = $this->websiteService->delete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/websites/repeat/delete`：自动删除重名网址，每组只留最小或最大 id。
     * 物理删除是破坏性操作，权限点 `website.delete`；请求体只接受 `retain`（min/max）。
     */
    public function deleteRepeats(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff(array_keys($data), ['retain']) !== [] || !is_string($data['retain'] ?? null)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->websiteService->deleteRepeats($data['retain']), (string) $this->request->traceId);
    }

    public function batch(): Response
    {
        // ：filter 模式登记后台任务（返回任务详情），ids 模式同步执行。
        return $this->dispatchContentBatch('website', 'website', fn (array $data): array => $this->websiteService->batch($data));
    }

    /**
     * `GET /admin/websites/batch-tasks/{id}`：按筛选批量任务的进度。
     */
    public function batchTask(int $id): Response
    {
        return $this->contentBatchTask('website', $id);
    }

    /**
     * `POST /admin/websites/check-back-link`（，v10 网址列表「检测」`view_new/website/index.html:130` →
     * `Index::check_back_link`）：`{url}`（网址的跳转地址），权限 `website.update`（路由层）。判定同友情链接的检测
     * （{@see LinkBackCheckService}），返回 `{normal, site_url, wap_url, error}`。
     */
    public function checkBackLink(): Response
    {
        $data = (array) $this->request->post();

        if (array_diff_key($data, ['url' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, LinkCheckBackLinkValidate::class);

        return ApiResponse::ok($this->backCheckService->check((string) $data['url']), (string) $this->request->traceId);
    }
}
