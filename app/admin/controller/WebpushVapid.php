<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\webpush\VapidKeyGenerator;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * `POST /admin/config/webpush/vapid-keys`：无请求体，业务在 `VapidKeyGenerator`。
 */
final class WebpushVapid extends BaseController
{
    public function __construct(App $app, private readonly VapidKeyGenerator $vapidKeyGenerator)
    {
        parent::__construct($app);
    }

    public function generate(): Response
    {
        return ApiResponse::ok($this->vapidKeyGenerator->generateAndSave(), (string) $this->request->traceId);
    }
}
