<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\OptionsService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台选项字典读写（docs/contracts/openapi.yaml admin-options 标签，
 * 阶段 1「配置入库」计划做法第 4 条）。
 */
final class Options extends BaseController
{
    public function __construct(App $app, private readonly OptionsService $optionsService)
    {
        parent::__construct($app);
    }

    public function show(string $key): Response
    {
        $data = $this->optionsService->get($key);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function update(string $key): Response
    {
        $data = $this->request->put();

        $updated = $this->optionsService->update($key, $data);

        return ApiResponse::ok($updated, (string) $this->request->traceId);
    }
}
