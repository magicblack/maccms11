<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\DomainService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台多域名绑定管理（docs/contracts/openapi.yaml admin-domain 标签，
 * 阶段 14「SEO、静态化、多域名」计划任务包 14A）。字段级校验、唯一索引
 * 冲突转错误码、绑定目标存在性校验、缓存失效全在 `DomainService`（同
 * `Link` 控制器既定分工），本类只做入参编排。
 *
 * 列表只支持 `page`/`per_page`，出现登记之外的查询键一律 422（同
 * `Points`/`Comment`/`Notification`/`Danmaku` 等既有列表端点写法）。
 */
final class Domain extends BaseController
{
    public function __construct(App $app, private readonly DomainService $domainService)
    {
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

        $result = $this->domainService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->domainService->detail($id), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $domain = $this->domainService->create($data);

        return ApiResponse::ok($domain, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $domain = $this->domainService->update($id, $data);

        return ApiResponse::ok($domain, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->domainService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        if (array_diff_key($data, ['status' => true]) !== [] || !array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $domain = $this->domainService->updateStatus($id, $data['status']);

        return ApiResponse::ok($domain, (string) $this->request->traceId);
    }
}
