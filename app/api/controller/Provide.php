<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\provide\ProvideService;
use app\common\service\provide\ProvideXmlRenderer;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 对外供应（docs/contracts/openapi.yaml api-provide 标签，阶段 8「采集与
 * 数据交换」计划任务包 8C「对外供应 + 外部接收」）：`GET /api/provide/
 * {vod|art|manga}`。只做「校验路径类型 → 调用 ProvideService → 按 `at`
 * 选择渲染」，鉴权/限流/开关/缓存/字段拼装规则全在
 * `app\common\service\provide\ProvideService`。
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
