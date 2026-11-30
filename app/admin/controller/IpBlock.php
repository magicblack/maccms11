<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\security\IpBlockService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\AdminIpBlockCreateValidate;
use app\common\validate\AdminIpBlocksListValidate;
use think\App;
use think\Response;

/**
 * IP 封禁管理（阶段 17「监控与安全」计划任务包 17D，取舍 5/6）。业务
 * 逻辑全部在 `app\common\service\security\IpBlockService`，本类只做
 * 「校验形状 → 调用 Service → 出参」。权限点：列表 `security.read`，
 * 创建/解封 `security.update`。
 *
 * 列表出现登记之外的查询键一律 422（同 `app\admin\controller\Audit::index()`
 * 既定写法）。
 */
final class IpBlock extends BaseController
{
    /** @var array<string, bool> */
    private const LIST_KNOWN_KEYS = [
        'source'   => true,
        'active'   => true,
        'page'     => true,
        'per_page' => true,
    ];

    public function __construct(App $app, private readonly IpBlockService $ipBlockService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminIpBlocksListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        $result = $this->ipBlockService->adminList($query, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ip-blocks`：手动创建封禁。取舍 5 的三条（可解/白名单/
     * 有原因）在 `IpBlockService::create()` 落地，见该类文档。
     */
    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminIpBlockCreateValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $duration  = array_key_exists('duration_seconds', $data) ? (int) $data['duration_seconds'] : null;
        $permanent = array_key_exists('permanent', $data) && filter_var($data['permanent'], FILTER_VALIDATE_BOOLEAN);

        // 永久与限时互斥（同给 422）由 `IpBlockService::create()` 判定；`permanent=false` 与 `duration_seconds` 同给是合法的。
        $result = $this->ipBlockService->create(
            (string) $data['ip_or_cidr'],
            (string) ($data['reason'] ?? ''),
            'manual',
            (string) $admin->name,
            $duration,
            $permanent,
            ClientIp::resolve($this->request),
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ip-blocks/unban`：按目标解封，幂等。
     */
    public function unban(): Response
    {
        $data = (array) $this->request->post();
        if (array_keys($data) !== ['ip_or_cidr'] || !is_string($data['ip_or_cidr']) || strlen($data['ip_or_cidr']) > 64) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok(['revoked' => $this->ipBlockService->revokeByTarget(trim($data['ip_or_cidr']), (string) $admin->name)], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/ip-blocks/:id`：解封，正常情况下立即生效（验收标准
     * 6 第一条）。
     */
    public function destroy(int $id): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $this->ipBlockService->revoke($id, (string) $admin->name);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
