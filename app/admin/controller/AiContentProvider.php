<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\ai\AiContentProviderService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * AI 内容设置页的服务商辅助端点，见 {@see AiContentProviderService}。
 */
final class AiContentProvider extends BaseController
{
    public function __construct(App $app, private readonly AiContentProviderService $service)
    {
        parent::__construct($app);
    }

    /** `GET /admin/ai/content/models?provider=`：provider 不在六个服务商内 422。 */
    public function models(): Response
    {
        return ApiResponse::ok(['items' => $this->service->models((string) $this->request->get('provider', ''))], (string) $this->request->traceId);
    }

    /** `POST /admin/ai/content/test`：用已保存的 `ai_content` 通道测试连接，每位管理员每分钟 3 次。 */
    public function test(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok($this->service->test((int) $admin->id), (string) $this->request->traceId);
    }
}
