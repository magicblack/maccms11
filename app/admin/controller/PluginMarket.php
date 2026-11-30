<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\AdminAuthService;
use app\common\service\plugin\market\MarketPluginVersionService;
use app\common\service\plugin\market\PluginMarketService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

final class PluginMarket extends BaseController
{
    public function __construct(
        App $app,
        private readonly PluginMarketService $marketService,
        private readonly AdminAuthService $adminAuthService,
        private readonly MarketPluginVersionService $versionService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $search = $this->request->get('search', '');

        return ApiResponse::ok($this->marketService->catalog(is_string($search) ? mb_substr($search, 0, 100) : ''), (string) $this->request->traceId);
    }

    public function install(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff(array_keys($data), ['id']) !== [] || !is_string($data['id'] ?? null) || $data['id'] === '') {
            throw new \app\common\exception\ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }
        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin === null ? 0 : (int) $admin->id;
        $result  = $this->marketService->installConfigured($data['id'], $adminId, ClientIp::resolve($this->request));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** `GET /admin/plugin-market/{slug}/versions`（`plugin_market.read`）：历史版本与最近的切换事件。 */
    public function versions(string $slug): Response
    {
        return ApiResponse::ok($this->versionService->versions($slug), (string) $this->request->traceId);
    }

    /** `POST /admin/plugin-market/{slug}/rollback`（`plugin_market.install`）：切换到任一保留的版本（回滚或升级）。 */
    public function rollback(string $slug): Response
    {
        $data = (array) $this->request->post();
        if (array_diff(array_keys($data), ['version']) !== [] || !is_string($data['version'] ?? null)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $admin  = $this->request->authUser;
        $result = $this->versionService->switch($slug, $data['version'], $admin instanceof Admin ? $admin : null);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function refresh(): Response
    {
        $admin = $this->adminAuthService->resolveRequestAdmin($this->request);

        return ApiResponse::ok($this->marketService->refreshCatalog($admin === null ? 0 : (int) $admin->id, ClientIp::resolve($this->request)), (string) $this->request->traceId);
    }
}
