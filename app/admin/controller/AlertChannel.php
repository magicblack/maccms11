<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\AlertChannel as AlertChannelEnum;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\alert\AlertDispatcher;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * `POST /admin/alert-channels/{channel}/test`：按渠道名直接测试全局渠道配置，不需要先有规则。
 */
final class AlertChannel extends BaseController
{
    public function __construct(App $app, private readonly AlertDispatcher $dispatcher)
    {
        parent::__construct($app);
    }

    public function test(string $channel): Response
    {
        $case = AlertChannelEnum::tryFrom($channel);
        if ($case === null || $this->request->post() !== [] || $this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->dispatcher->testChannel($case, time()), (string) $this->request->traceId);
    }
}
