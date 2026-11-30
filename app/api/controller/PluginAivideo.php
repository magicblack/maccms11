<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\plugin\aivideo\AivideoAdminService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * `GET /api/plugins/aivideo/cron`：给不用 scheduler 的站点从外部计划任务推进一次
 * AI 短视频任务。token 取请求头 `x-mpt-token` 或参数 `token`；校验、限频、插件启用检查在 {@see AivideoAdminService::cron()}。
 */
final class PluginAivideo extends BaseController
{
    public function __construct(App $app, private readonly AivideoAdminService $service)
    {
        parent::__construct($app);
    }

    public function cron(): Response
    {
        $header = $this->request->header('x-mpt-token', '');
        $token  = is_string($header) ? $header : '';
        if ($token === '') {
            $raw   = $this->request->get('token', '');
            $token = is_string($raw) ? $raw : '';
        }
        $limit = filter_var($this->request->get('limit', 0), FILTER_VALIDATE_INT);

        return ApiResponse::ok($this->service->cron(ClientIp::resolve($this->request), $token, $limit === false ? 0 : $limit), (string) $this->request->traceId);
    }
}
