<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 前台/开放的公开站点信息（docs/contracts/openapi.yaml api-site 标签，
 * 阶段 1「配置入库」计划）。不含任何敏感项，公开字段由
 * app\common\service\ConfigService::publicSite() 统一收敛。
 */
final class Site extends BaseController
{
    public function __construct(App $app, private readonly ConfigService $configService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $data = $this->configService->publicSite();

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
