<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\ai\AdminAssistantService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAssistantChatValidate;
use think\App;
use think\Response;

/**
 * 后台悬浮「`?`」助手。业务逻辑全部在
 * `app\common\service\ai\AdminAssistantService`——本控制器只做「入参校验
 * → 调 Service → 出参」（规范新铁律 2）。两个动作均只挂 `AdminAuth`，不挂
 * `AdminPermission`（v10 `Base.php:63-71` 对应接口不走菜单权限点，避免
 * 升级后子管理员被默认拒绝）；`access_scope=super` 时的更细粒度判断在
 * Service 内部按 `Admin::hasPermission('*')` 完成。
 */
final class Assistant extends BaseController
{
    public function __construct(App $app, private readonly AdminAssistantService $adminAssistantService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /admin/ai/assistant/status`。
     */
    public function status(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->adminAssistantService->status($admin);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/ai/assistant/chat`。
     */
    public function chat(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminAssistantChatValidate::class);

        $allowedKeys = ['message' => true, 'history' => true, 'locale' => true, 'menu_labels' => true];
        if (array_diff_key($data, $allowedKeys) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $message = isset($data['message']) ? (string) $data['message'] : '';
        $history = isset($data['history']) && is_array($data['history']) ? $data['history'] : [];
        // ：后台界面语言与该语言下的侧栏菜单名，由 admin-ui 提供（见 AdminAssistantService::chat()）。
        $locale     = isset($data['locale']) ? (string) $data['locale'] : null;
        $menuLabels = isset($data['menu_labels']) && is_array($data['menu_labels']) ? $data['menu_labels'] : [];

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->adminAssistantService->chat($admin, $message, $history, $locale, $menuLabels);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
