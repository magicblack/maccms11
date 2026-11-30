<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\template\market\TemplateMarketService;
use app\common\service\template\TemplateActivationService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 模板市场后台端点。只做「入参校验 → 调用 Service → 出参」：
 * 目录 / 刷新 / 安装走 {@see TemplateMarketService}，启用走 {@see TemplateActivationService}。
 */
final class TemplateMarket extends BaseController
{
    public function __construct(
        App $app,
        private readonly TemplateActivationService $activationService,
        private readonly TemplateMarketService $marketService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    /** `GET /admin/template-market`（`template_market.read`）。 */
    public function index(): Response
    {
        return ApiResponse::ok($this->marketService->catalog(), (string) $this->request->traceId);
    }

    /** `POST /admin/template-market/refresh`（`template_market.read`）。 */
    public function refresh(): Response
    {
        return ApiResponse::ok($this->marketService->refreshCatalog(), (string) $this->request->traceId);
    }

    /** `POST /admin/template-market/install`（`template_market.install`）：`{id}`。 */
    public function install(): Response
    {
        $data = (array) $this->request->post();
        $id   = $data['id'] ?? null;
        if (array_diff(array_keys($data), ['id']) !== [] || !is_string($id) || $id === '' || strlen($id) > 64) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $admin = $this->adminAuthService->resolveRequestAdmin($this->request);

        return ApiResponse::ok($this->marketService->install($id, $admin === null ? 0 : (int) $admin->id), (string) $this->request->traceId);
    }

    /** `POST /admin/template-market/activate`（`template_market.activate`）：`{dir, version?}`。 */
    public function activate(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff(array_keys($data), ['dir', 'version']) !== []
            || !is_string($data['dir'] ?? null)
            || (array_key_exists('version', $data) && !is_string($data['version']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->activationService->activate($data['dir'], $data['version'] ?? null);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
