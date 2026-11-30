<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\provide\IngestService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 外部接收入库（docs/contracts/openapi.yaml api-ingest 标签，阶段 8「采集
 * 与数据交换」计划任务包 8C「对外供应 + 外部接收」）：`POST /api/ingest/
 * {vod|art|manga}`。只做「校验路径类型 → 调用 IngestService → 出参」，
 * 鉴权/限流/校验/入库规则全在 `app\common\service\provide\IngestService`
 * （复用 `CollectIngestService` 管线，不复制规则）。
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
