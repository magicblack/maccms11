<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\audit\AdminAuditService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAuditsListValidate;
use think\App;
use think\Response;

/**
 * 后台管理员操作审计只读列表/详情（`docs/contracts/openapi.yaml`
 * admin-audits 标签，阶段 17「监控与安全」计划任务包 17A），权限点
 * `audit.read`。**不提供 update/delete 端点**（取舍 1：审计只追加，
 * 唯一的清理入口是 `php think audit:prune`）。业务逻辑全部在
 * `app\common\service\audit\AdminAuditService`，本类只做「校验形状 →
 * 调用 Service → 出参」。
 *
 * 列表出现登记之外的查询键一律 422（同
 * `app\admin\controller\PaymentCallback::index()` 既定写法）。
 */
final class Audit extends BaseController
{
    /** @var array<string, bool> */
    private const LIST_KNOWN_KEYS = [
        'admin_id'        => true,
        'action'          => true,
        'success'         => true,
        'target_resource' => true,
        'keyword'         => true,
        'method'          => true,
        'from'            => true,
        'to'              => true,
        'page'            => true,
        'per_page'        => true,
    ];

    public function __construct(App $app, private readonly AdminAuditService $auditService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAuditsListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->auditService->adminList($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $result = $this->auditService->adminShow($id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
