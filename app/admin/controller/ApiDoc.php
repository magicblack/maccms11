<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\apidoc\ApiDocSpecService;
use think\App;
use think\Response;

/**
 * 后台「API 文档」。权限点 `api_doc.read`。
 *
 * 响应体直接是 OpenAPI 对象、不套成功信封（同 v10，Swagger UI 与下载按钮都要原样的文档）。
 */
final class ApiDoc extends BaseController
{
    public function __construct(App $app, private readonly ApiDocSpecService $apiDocSpecService)
    {
        parent::__construct($app);
    }

    public function openapi(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // v10 `apiBaseUrl()`：当前请求的协议、域名与安装子目录；v11 旧入口路径自带 `api.php/` 前缀，所以 server 到子目录为止。
        $baseUrl = $this->request->scheme() . '://' . $this->request->host() . rtrim($this->request->installDir(), '/');

        return Response::create($this->apiDocSpecService->spec($baseUrl), 'json')
            ->options(['json_encode_param' => JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES])
            ->header(['X-Trace-Id' => (string) $this->request->traceId]);
    }
}
