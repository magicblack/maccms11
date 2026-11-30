<?php

declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\common\service\provide\IngestService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 对外 API v1 接收编排（阶段 15「API 平台」计划任务包 15D「对外端点编排与
 * 文档」，`content:ingest` scope——写操作，取舍 6：默认不授予，站长须显式
 * 勾选）：`POST /openapi/v1/ingest/{vod|art|manga}`。与 `POST /api/ingest/
 * {type}`（阶段 8 任务包 8C，`app\api\controller\Ingest::create()`）逐字节
 * 相同的处理逻辑，复用同一个 `IngestService`，不复制/不修改任何一条入库
 * 规则——本类只是把这个已有能力也挂到 `/openapi/v1/` 路由组下，叠加应用级
 * HMAC 签名鉴权 + scope + 配额。
 *
 * `IngestService::ingest()` 内部仍会按 `config.provide.ingest_token_<type>`
 * 校验 `?key=` 这一层既有令牌，与应用级签名鉴权独立生效、互不替代。
 */
final class Ingest extends BaseController
{
    public function __construct(App $app, private readonly IngestService $ingestService)
    {
        parent::__construct($app);
    }

    public function create(string $type): Response
    {
        $body     = (array) $this->request->post();
        $key      = (string) $this->request->get('key', '');
        $clientIp = ClientIp::rateLimitBucket(ClientIp::resolve($this->request));

        $results = $this->ingestService->ingest($type, $body, $key, $clientIp);

        return ApiResponse::ok(['results' => $results], (string) $this->request->traceId);
    }
}
