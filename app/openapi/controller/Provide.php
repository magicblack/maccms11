<?php

declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\common\service\provide\ProvideService;
use app\common\service\provide\ProvideXmlRenderer;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 对外 API v1 供应编排（阶段 15「API 平台」计划任务包 15D「对外端点编排与
 * 文档」，`content:read` scope）：`GET /openapi/v1/provide/{vod|art|manga}`。
 * 与 `GET /api/provide/{type}`（阶段 8 任务包 8C，`app\api\controller\
 * Provide::show()`）逐字节相同的处理逻辑，复用同一个 `ProvideService`/
 * `ProvideXmlRenderer`，不复制/不修改任何一条业务规则——本类只是把这个
 * 已有能力也挂到 `/openapi/v1/` 路由组下，叠加应用级 HMAC 签名鉴权 + scope
 * + 配额（15A-15C 的统一应用凭据体系）。
 *
 * `ProvideService::query()` 内部仍会按 `config.provide.auth_<type>` 校验
 * `?key=` 这一层站点对站点的既有令牌——两层鉴权独立生效，互不替代：站长
 * 若继续启用 `auth_<type>`，第三方应用除了通过签名鉴权，仍要在查询串带上
 * 正确的 `key`。
 */
final class Provide extends BaseController
{
    public function __construct(App $app, private readonly ProvideService $provideService)
    {
        parent::__construct($app);
    }

    public function show(string $type): Response
    {
        $query    = $this->request->get();
        $clientIp = ClientIp::rateLimitBucket(ClientIp::resolve($this->request));

        $result = $this->provideService->query($type, $query, $clientIp);

        $rich = in_array($query['ac'] ?? '', ['videolist', 'detail'], true);

        if (($query['at'] ?? '') === 'xml') {
            $xml = ProvideXmlRenderer::render($type, $rich, $result);

            return Response::create($xml, 'xml')->header(['X-Trace-Id' => (string) $this->request->traceId]);
        }

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
