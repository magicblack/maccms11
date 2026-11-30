<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\VodAuditRuleHitService;
use app\common\service\VodAuditRuleService;
use app\common\util\ApiResponse;
use app\common\validate\VodAuditRuleHitsValidate;
use app\common\validate\VodAuditRuleListValidate;
use think\App;
use think\Response;

/**
 * 影片自动审核规则 CRUD（docs/contracts/openapi.yaml admin-vod-audit-rule
 * 标签，阶段 2B「影片核心」计划）。字段少且都是标量，未知键/类型/长度校验
 * 仍放在 `VodAuditRuleService`（与 `Vod` 控制器同一分工，见其文档注释）。
 *
 * `hits()`（阶段 17「监控与安全」计划任务包 17F）：只读子资源，返回某一条
 * 规则的命中次数与最近命中样本，业务逻辑在 `VodAuditRuleHitService`。
 */
final class VodAuditRule extends BaseController
{
    public function __construct(
        App $app,
        private readonly VodAuditRuleService $service,
        private readonly VodAuditRuleHitService $hitService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        if (array_diff(array_keys($query), ['page', 'per_page', 'status', 'type', 'wd']) !== []
            || (array_key_exists('wd', $query) && !is_string($query['wd']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($query, VodAuditRuleListValidate::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $filter = [];
        if (isset($query['status']) && $query['status'] !== '') {
            $filter['status'] = (int) $query['status'];
        }
        if (isset($query['type']) && $query['type'] !== '') {
            $filter['type'] = (string) $query['type'];
        }
        if (isset($query['wd']) && trim($query['wd']) !== '') {
            $filter['wd'] = trim($query['wd']);
        }

        $result = $this->service->list($page, $perPage, $filter);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $rule = $this->service->create($data);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $rule = $this->service->update($id, $data);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->service->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /** `GET /admin/vod-audit-rules/:id/hits` */
    public function hits(int $id): Response
    {
        $query = $this->request->get();
        $this->validate($query, VodAuditRuleHitsValidate::class);
        self::assertKnownKeys($query, ['limit']);

        $limit = array_key_exists('limit', $query) && $query['limit'] !== '' ? (int) $query['limit'] : null;

        $result = $this->hitService->hitsForRule($id, $limit);

        return ApiResponse::ok(['rule_id' => $id] + $result, (string) $this->request->traceId);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     *
     * @throws ApiException validation_failed
     */
    private static function assertKnownKeys(array $query, array $allowedKeys): void
    {
        $allowed = array_fill_keys($allowedKeys, true);
        if (array_diff_key($query, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
