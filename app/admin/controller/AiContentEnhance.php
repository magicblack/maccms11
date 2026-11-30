<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\AiContentEnhanceService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAiContentEnhanceValidate;
use think\App;
use think\Response;

/**
 * 编辑页字段 AI 润色，见 {@see AiContentEnhanceService}。
 */
final class AiContentEnhance extends BaseController
{
    public function __construct(App $app, private readonly AiContentEnhanceService $service)
    {
        parent::__construct($app);
    }

    /** `GET /admin/ai/content/enhance`：编辑页是否显示润色按钮。 */
    public function status(): Response
    {
        return ApiResponse::ok($this->service->status(), (string) $this->request->traceId);
    }

    /** `POST /admin/ai/content/enhance`：每位管理员每分钟 30 次。 */
    public function enhance(): Response
    {
        $body = (array) $this->request->post();
        if (array_diff_key($body, ['draft' => true, 'field' => true, 'title' => true, 'content_type' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($body, AdminAiContentEnhanceValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok($this->service->enhance(
            (int) $admin->id,
            (string) $body['draft'],
            (string) ($body['field'] ?? 'blurb') ?: 'blurb',
            trim((string) ($body['title'] ?? '')),
            (string) ($body['content_type'] ?? 'video') ?: 'video',
        ), (string) $this->request->traceId);
    }
}
