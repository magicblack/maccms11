<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\update\UpdateWakeService;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 官方更新「唤醒检查」触发器（docs/contracts/openapi.yaml api-update 标签，
 * docs/contracts/update-protocol.md §18，）。
 *
 * 只做「方法/入参校验 → 调 Service → 固定出参」，不含业务逻辑：
 * - 非 POST → 405（无副作用，避免浏览器预取/爬虫误触）；
 * - 任何查询参数或非空请求体 → 422（端点不接受任何参数，触发器不携带授权）；
 * - 成功/合并/无更新/检查失败一律 `202` + `{"status":"ok"}`（不泄漏版本与状态）；
 * - 触发器关闭 404、同 IP 超限 429 由 Service 抛 `ApiException`（全局异常处理器出信封）。
 */
final class Update extends BaseController
{
    public function __construct(App $app, private readonly UpdateWakeService $service)
    {
        parent::__construct($app);
    }

    public function wake(): Response
    {
        if (strtoupper((string) $this->request->method()) !== 'POST') {
            throw new ApiException(ErrorCode::MethodNotAllowed);
        }
        if ((array) $this->request->get() !== [] || $this->hasBody()) {
            throw new ApiException(ErrorCode::ValidationFailed, null, [], 'body');
        }

        $this->service->wake(ClientIp::resolve($this->request));

        return json(['status' => 'ok'], 202);
    }

    /**
     * 请求体必须为空。JSON 与表单两种形态都算：框架解析过的 `post()` 非空，或原始字节非空。
     */
    private function hasBody(): bool
    {
        if ((array) $this->request->post() !== []) {
            return true;
        }

        return trim((string) $this->request->getContent()) !== '';
    }
}
