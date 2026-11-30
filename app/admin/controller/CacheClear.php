<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\CacheClearService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台「清除缓存」，权限点 `cache.clear`（新增）。业务逻辑全在
 * `app\common\service\CacheClearService`。
 */
final class CacheClear extends BaseController
{
    public function __construct(App $app, private readonly CacheClearService $cacheClearService)
    {
        parent::__construct($app);
    }

    /** `POST /admin/cache/clear`：不接受任何入参（有请求体或查询参数一律 422）。 */
    public function clear(): Response
    {
        if ($this->request->get() !== [] || (array) $this->request->post() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->cacheClearService->clearAll(), (string) $this->request->traceId);
    }
}
