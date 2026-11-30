<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\SystemAboutService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

final class SystemAbout extends BaseController
{
    public function __construct(App $app, private readonly SystemAboutService $aboutService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->aboutService->about($this->request), (string) $this->request->traceId);
    }
}
