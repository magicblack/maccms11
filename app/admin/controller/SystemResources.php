<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\monitor\SystemResourceService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

final class SystemResources extends BaseController
{
    public function __construct(App $app, private readonly SystemResourceService $resources)
    {
        parent::__construct($app);
    }

    public function resources(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->resources->snapshot(), (string) $this->request->traceId);
    }
}
