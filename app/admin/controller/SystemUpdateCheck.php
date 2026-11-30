<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\update\UpdateCheckService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * `GET /admin/system/update-check`：只读的新版本检查，不接受任何查询参数。
 * 业务全部在 {@see UpdateCheckService}，本类只做「校验形状 → 调 Service → 出参」。
 */
final class SystemUpdateCheck extends BaseController
{
    public function __construct(App $app, private readonly UpdateCheckService $updateCheckService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->updateCheckService->check(), (string) $this->request->traceId);
    }
}
