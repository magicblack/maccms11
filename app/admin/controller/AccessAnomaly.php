<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\security\AccessAnomalyService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAccessAnomaliesListValidate;
use think\App;
use think\Response;

/**
 * 异常访问检测事件只读列表（阶段 17「监控与安全」计划任务包 17D）。
 * 权限点 `security.read`。**不提供** update/delete 端点——处置动作由
 * `AnomalyDetector` 自动完成，人工干预走 `app\admin\controller\IpBlock`
 * （解封）或调整 `config.security` 阈值，不直接改写检测事件本身。
 */
final class AccessAnomaly extends BaseController
{
    /** @var array<string, bool> */
    private const LIST_KNOWN_KEYS = [
        'type'          => true,
        'ip_or_segment' => true,
        'disposition'   => true,
        'from'          => true,
        'to'            => true,
        'page'          => true,
        'per_page'      => true,
    ];

    public function __construct(App $app, private readonly AccessAnomalyService $accessAnomalyService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAccessAnomaliesListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->accessAnomalyService->adminList($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }
}
