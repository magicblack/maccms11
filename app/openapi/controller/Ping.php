<?php

declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\common\util\ApiResponse;
use think\Response;

/**
 * 对外 API v1 存活 + 签名自检探针（阶段 15「API 平台」计划任务包 15D
 * 「对外端点编排与文档」）：`GET /openapi/v1/ping`。挂 `OpenApiAuthMiddleware`
 * （`content:read` scope）与 `OpenApiQuotaMiddleware`——第三方接入方可以用
 * 这个端点验证自己的 HMAC 签名实现是否正确、应用是否启用/未超配额，而不必
 * 拿真实内容端点去试错。响应体不携带任何与应用相关的信息（不回显 app_id
 * 等），成功即代表"这次请求携带的签名/时间戳/nonce/scope/配额全部通过"。
 */
final class Ping extends BaseController
{
    public function index(): Response
    {
        return ApiResponse::ok((object) ['pong' => true], (string) $this->request->traceId);
    }
}
