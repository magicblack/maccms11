<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\contentcheck\ContentCheckAdminService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 资源检测日志与管理员启停（docs/contracts/openapi.yaml admin-resource-check，）。
 */
final class ResourceCheck extends BaseController
{
    public function __construct(App $app, private readonly ContentCheckAdminService $service)
    {
        parent::__construct($app);
    }

    public function logs(): Response
    {
        $result = $this->service->listLogs($this->request->get());

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function meta(): Response
    {
        return ApiResponse::ok($this->service->meta(), (string) $this->request->traceId);
    }

    public function record(): Response
    {
        $module = (string) $this->request->get('module', '');
        $id     = (int) $this->request->get('id', 0);

        return ApiResponse::ok($this->service->record($module, $id), (string) $this->request->traceId);
    }

    public function enable(): Response
    {
        $data = (array) $this->request->post();
        $this->assertToggleBody($data, reasonRequired: false);
        $admin = $this->adminName();

        return ApiResponse::ok(
            $this->service->enable((int) $data['mid'], array_values((array) $data['ids']), $admin, isset($data['reason']) ? (string) $data['reason'] : ''),
            (string) $this->request->traceId,
        );
    }

    public function disable(): Response
    {
        $data = (array) $this->request->post();
        $this->assertToggleBody($data, reasonRequired: true);
        $admin = $this->adminName();

        return ApiResponse::ok(
            $this->service->disable((int) $data['mid'], array_values((array) $data['ids']), $admin, (string) $data['reason']),
            (string) $this->request->traceId,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertToggleBody(array $data, bool $reasonRequired): void
    {
        $allowed = ['mid' => true, 'ids' => true, 'reason' => true];
        if (array_diff_key($data, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!array_key_exists('mid', $data) || !array_key_exists('ids', $data) || !is_array($data['ids'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!is_int($data['mid']) && !(is_string($data['mid']) && ctype_digit((string) $data['mid']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($reasonRequired && (!array_key_exists('reason', $data) || !is_string($data['reason']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!$reasonRequired && array_key_exists('reason', $data) && !is_string($data['reason'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function adminName(): string
    {
        $admin = $this->request->authUser;
        if (is_object($admin) && isset($admin->name) && is_string($admin->name) && $admin->name !== '') {
            return $admin->name;
        }

        return 'admin';
    }
}
