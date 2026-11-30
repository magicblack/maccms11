<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\social\SocialBroadcaster;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * `GET /api/social/realtime-config`：社交实时推送配置发现，照 v10 `GET /addons/socialws/index/config`。
 * 公开，不挂 `UserAuth`；业务逻辑在 `SocialBroadcaster::realtimeConfig()`。
 */
final class SocialRealtime extends BaseController
{
    public function __construct(App $app, private readonly SocialBroadcaster $broadcaster)
    {
        parent::__construct($app);
    }

    public function config(): Response
    {
        return ApiResponse::ok($this->broadcaster->realtimeConfig(), (string) $this->request->traceId);
    }
}
