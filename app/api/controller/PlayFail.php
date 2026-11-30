<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\playfail\PlayFailReportService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 前台播放失败反馈上报（docs/contracts/openapi.yaml api-play-fail 标签，
 * docs/contracts/theme-data.md「友情链接」旁「播放失败反馈」一节，阶段 12
 * 「后台管理全集」计划任务包 12C）。无鉴权公开端点，防滥用设计见
 * `PlayFailReportService` 类文档。
 */
final class PlayFail extends BaseController
{
    public function __construct(App $app, private readonly PlayFailReportService $service)
    {
        parent::__construct($app);
    }

    public function report(): Response
    {
        $this->service->report(ClientIp::resolve($this->request), (array) $this->request->post());

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
