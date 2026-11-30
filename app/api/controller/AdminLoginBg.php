<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\plugin\adminloginbg\AdminLoginBgQueryService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 前台/开放的后台登录背景查询（docs/contracts/openapi.yaml
 * api-adminloginbg 标签，阶段 18「插件体系」计划任务包 18B）。免鉴权
 * 公开端点，路由先例同 `app\api\controller\Site::show()`（`GET /api/site`）
 * 与 `app\api\controller\PlayFail::report()`——`completeMatch()`、无
 * `security` 声明。
 *
 * 限频与响应字段裁剪全部在 `AdminLoginBgQueryService::presentForPublic()`
 * （计划「18B–18E 派单前的范围裁定」：限频必须走既有
 * `SocialRateLimiter`，`$domain` 取 `admin_login_bg`），本控制器只做
 * 「取客户端 IP → 调用 Service → 出参」。
 */
final class AdminLoginBg extends BaseController
{
    public function __construct(App $app, private readonly AdminLoginBgQueryService $service)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $ipBucket = ClientIp::rateLimitBucket(ClientIp::resolve($this->request));

        $data = $this->service->presentForPublic($ipBucket);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
