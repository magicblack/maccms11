<?php

declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\common\service\openapi\OpenApiSpecService;
use think\App;
use think\Response;

/**
 * 对外文档端点（阶段 15「API 平台」计划任务包 15D「对外端点编排与文档」，
 * v11 取舍 5）：`GET /openapi/v1/spec`，公开、不鉴权——面向尚未持有应用
 * 凭据的潜在接入方，同 Swagger UI/Redoc 的一贯做法（这些工具本身也需要
 * 先能拿到文档才谈得上后续申请凭据）。
 *
 * 响应体是**裸的 OpenAPI 3.1 文档 JSON**（`openapi`/`info`/`servers`/
 * `paths`/`components` 五个顶层键），**不套用**站内统一的
 * `{status,data,trace_id}` 信封——这份文档要能被标准 OpenAPI 工具链
 * （Swagger UI/Redoc/代码生成器）直接吃进去，套一层信封会让这些工具全部
 * 解析失败。`X-Trace-Id` 仍写进响应头（不进 body），排障时依旧可用。
 */
final class Spec extends BaseController
{
    public function __construct(App $app, private readonly OpenApiSpecService $specService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        return json($this->specService->filtered())
            ->header(['X-Trace-Id' => (string) $this->request->traceId]);
    }
}
