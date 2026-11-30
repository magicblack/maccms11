<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\security\AccessRelationService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 会员访问风控日志关联研判（docs/contracts/openapi.yaml admin-security
 * 标签，阶段 19「运维支撑与合规收尾」计划任务包 19S，对应 v10
 * `UserAccessLog::info()`）。只读，权限点复用既有 `security.read`（同
 * `ip-blocks`/`access-anomalies` 同一域）。只做入参校验 → 调用
 * `app\common\service\security\AccessRelationService` → 出参，业务逻辑
 * 全部在 Service。
 */
final class AccessRelation extends BaseController
{
    public function __construct(App $app, private readonly AccessRelationService $accessRelationService)
    {
        parent::__construct($app);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->accessRelationService->relatedForUser($id), (string) $this->request->traceId);
    }
}
