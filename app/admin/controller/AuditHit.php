<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\VodAuditRuleHitService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAuditHitsListValidate;
use think\App;
use think\Response;

/**
 * 影片自动审核规则命中记录，跨规则只读列表（docs/contracts/openapi.yaml
 * admin-vod-audit-rule 标签，阶段 17「监控与安全」计划任务包 17F「审核
 * 规则命中可观测性」）。业务逻辑在 `VodAuditRuleHitService`。
 */
final class AuditHit extends BaseController
{
    public function __construct(App $app, private readonly VodAuditRuleHitService $hitService)
    {
        parent::__construct($app);
    }

    /** `GET /admin/audit-hits` */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminAuditHitsListValidate::class);
        self::assertKnownKeys($query, ['page', 'per_page', 'rule_id']);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $ruleId  = array_key_exists('rule_id', $query) && $query['rule_id'] !== '' ? (int) $query['rule_id'] : null;

        $result = $this->hitService->listHits($page, $perPage, $ruleId);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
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
