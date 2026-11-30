<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\EditorAssistService;
use app\common\util\ApiResponse;
use app\common\validate\AdminEditorAssistValidate;
use think\App;
use think\Response;

/**
 * 编辑器 AI 写作/续写代理（「AI 后台助手」，对应 v10
 * `Upload::ueditorAi()`）。业务逻辑全部在
 * `app\common\service\ai\EditorAssistService`——本控制器只做「入参校验
 * → 调 Service → 出参」。只挂 `AdminAuth`（登录即可，同 v10）。
 */
final class EditorAssist extends BaseController
{
    public function __construct(App $app, private readonly EditorAssistService $editorAssistService)
    {
        parent::__construct($app);
    }

    /**
     * `POST /admin/ai/editor-assist`。
     */
    public function generate(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminEditorAssistValidate::class);

        $allowedKeys = ['system_prompt' => true, 'user_prompt' => true];
        if (array_diff_key($data, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $systemPrompt = isset($data['system_prompt']) ? (string) $data['system_prompt'] : '';
        $userPrompt   = isset($data['user_prompt']) ? (string) $data['user_prompt'] : '';

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->editorAssistService->generate((int) $admin->id, $systemPrompt, $userPrompt);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
