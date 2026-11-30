<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\CacheHealthService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * `POST /admin/system/cache-ping`：无请求体，业务在 `CacheHealthService`。
 */
final class SystemCache extends BaseController
{
    public function __construct(App $app, private readonly CacheHealthService $cacheHealthService)
    {
        parent::__construct($app);
    }

    public function ping(): Response
    {
        return ApiResponse::ok($this->cacheHealthService->ping(), (string) $this->request->traceId);
    }
}
