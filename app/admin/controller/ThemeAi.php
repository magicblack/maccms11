<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ai\ThemeAiImageService;
use app\common\service\ai\ThemeAiService;
use app\common\util\ApiResponse;
use app\common\validate\AdminThemeAiApplyValidate;
use app\common\validate\AdminThemeAiDetectValidate;
use app\common\validate\AdminThemeAiGenerateDesignValidate;
use app\common\validate\AdminThemeAiGenerateImageValidate;
use think\App;
use think\Response;

/**
 * 主题 AI 端点（，TPL-5 PR B1，路径 A：generate-design / detect /
 * generate-apply + 任务轮询）。权限点见路由（generate-design/generate-apply 另需
 * `theme_design.write` + `theme_design.publish`）。只做「入参校验 →
 * 调用 Service → 出参」（规范新铁律 2）；业务逻辑全部在
 * `app\common\service\ai\ThemeAiService`。写端点由全局 `AdminAuditLogger`
 * 自动入审计。AI 生成 Logo/头像权限点 `theme_ai.generate`，业务逻辑在 `ThemeAiImageService`。
 */
final class ThemeAi extends BaseController
{
    public function __construct(
        App $app,
        private readonly ThemeAiService $themeAiService,
        private readonly ThemeAiImageService $themeAiImageService,
    ) {
        parent::__construct($app);
    }

    /** `POST /admin/theme-ai/generate-design`：入队，返回任务号。 */
    public function generateDesign(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminThemeAiGenerateDesignValidate::class);
        $this->assertKnownKeys($data, ['spec', 'new_name', 'new_dir']);

        $adminId = $this->currentAdminId();
        $taskId  = $this->themeAiService->enqueueGenerateDesign(
            $adminId,
            (string) $data['spec'],
            isset($data['new_name']) ? (string) $data['new_name'] : null,
            isset($data['new_dir']) ? (string) $data['new_dir'] : null,
        );

        return ApiResponse::ok(['task_id' => $taskId], (string) $this->request->traceId, 201);
    }

    /** `POST /admin/theme-ai/detect`：入队（mode=text|image|url），返回任务号。 */
    public function detect(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminThemeAiDetectValidate::class);
        $this->assertKnownKeys($data, ['mode', 'spec', 'image_type', 'image_data', 'url']);

        $adminId = $this->currentAdminId();
        $taskId  = $this->themeAiService->enqueueDetect(
            $adminId,
            (string) ($data['mode'] ?? 'text'),
            (string) ($data['spec'] ?? ''),
            isset($data['image_type']) ? (string) $data['image_type'] : null,
            isset($data['image_data']) ? (string) $data['image_data'] : null,
            isset($data['url']) ? (string) $data['url'] : null,
        );

        return ApiResponse::ok(['task_id' => $taskId], (string) $this->request->traceId, 201);
    }

    /** `POST /admin/theme-ai/generate-apply`：同步应用审阅后的检测结果（不调 AI）。 */
    public function generateApply(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminThemeAiApplyValidate::class);
        $this->assertKnownKeys($data, ['colors', 'font_family', 'font_size', 'new_name', 'new_dir']);

        $result = $this->themeAiService->applyDetected(
            is_array($data['colors'] ?? null) ? $data['colors'] : [],
            (string) ($data['font_family'] ?? ''),
            (int) ($data['font_size'] ?? 16),
            isset($data['new_name']) ? (string) $data['new_name'] : null,
            isset($data['new_dir']) ? (string) $data['new_dir'] : null,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** `POST /admin/theme-ai/generate-image`：入队（kind=logo|avatar），返回任务号。 */
    public function generateImage(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminThemeAiGenerateImageValidate::class);
        $this->assertKnownKeys($data, ['kind', 'message']);
        // 值必须是字符串（数组/对象形状的 message 不进 Service）。
        if (!is_string($data['kind']) || (isset($data['message']) && !is_string($data['message']))) {
            throw new ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }

        $taskId = $this->themeAiImageService->enqueueGenerateImage(
            $this->currentAdminId(),
            $data['kind'],
            isset($data['message']) ? (string) $data['message'] : '',
        );

        return ApiResponse::ok(['task_id' => $taskId], (string) $this->request->traceId, 201);
    }

    /** `GET /admin/theme-ai/tasks/{id}`：任务轮询。 */
    public function task(string $id): Response
    {
        if (preg_match('/^\d{1,20}$/', $id) !== 1) {
            throw new ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->themeAiService->taskView((int) $id), (string) $this->request->traceId);
    }

    /** 当前登录管理员 id（`AdminAuth` 中间件已写入 `$request->authUser`）。 */
    private function currentAdminId(): int
    {
        $admin = $this->request->authUser;

        return $admin === null ? 0 : (int) $admin->id;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     *
     * @throws ApiException validation_failed
     */
    private static function assertKnownKeys(array $data, array $allowedKeys): void
    {
        $allowed = array_fill_keys($allowedKeys, true);
        if (array_diff_key($data, $allowed) !== []) {
            throw new ApiException(\app\common\enum\ErrorCode::ValidationFailed);
        }
    }
}
