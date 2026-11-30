<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\themedesign\ThemeDesignService;
use app\common\util\ApiResponse;
use app\common\validate\ThemeDesignCreateFromPresetValidate;
use app\common\validate\ThemeDesignDraftSaveValidate;
use app\common\validate\ThemeDesignPublishValidate;
use app\common\validate\ThemeDesignRollbackValidate;
use think\App;
use think\Response;

/**
 * 可视化主题设计器 A 段（docs/contracts/openapi.yaml `admin-theme-design` 标签、
 * docs/contracts/admin-theme-design.md，，权限点 `theme_design.read` /
 * `theme_design.write` / `theme_design.publish`）。
 *
 * 只做「入参校验 → 调用 Service → 出参」，业务逻辑全部在
 * `app\common\service\themedesign\ThemeDesignService`。写端点由全局
 * `AdminAuditLogger` 自动入审计。
 */
final class ThemeDesign extends BaseController
{
    public function __construct(App $app, private readonly ThemeDesignService $themeDesignService)
    {
        parent::__construct($app);
    }

    public function draft(string $dir): Response
    {
        return ApiResponse::ok($this->themeDesignService->load($dir), (string) $this->request->traceId);
    }

    public function saveDraft(string $dir): Response
    {
        $data = (array) $this->request->put();
        $this->validate($data, ThemeDesignDraftSaveValidate::class);
        if (!array_key_exists('data', $data) || !is_array($data['data'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $draft = $this->themeDesignService->saveStep($dir, (string) $data['step'], $data['data']);

        return ApiResponse::ok(['draft' => $draft], (string) $this->request->traceId);
    }

    public function createFromPreset(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ThemeDesignCreateFromPresetValidate::class);

        $result = $this->themeDesignService->createFromPreset(
            (string) $data['preset_id'],
            (string) $data['new_dir'],
            (string) $data['new_name'],
            isset($data['new_intro']) ? (string) $data['new_intro'] : '',
            isset($data['base_dir']) ? (string) $data['base_dir'] : null,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function publish(string $dir): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ThemeDesignPublishValidate::class);

        $result = $this->themeDesignService->publish(
            $dir,
            (string) ($data['mode'] ?? 'update'),
            isset($data['new_dir']) ? (string) $data['new_dir'] : null,
            isset($data['new_name']) ? (string) $data['new_name'] : null,
            isset($data['new_intro']) ? (string) $data['new_intro'] : null,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function history(string $dir): Response
    {
        return ApiResponse::ok(['items' => $this->themeDesignService->history($dir)], (string) $this->request->traceId);
    }

    public function rollback(string $dir): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ThemeDesignRollbackValidate::class);

        $draft = $this->themeDesignService->rollback($dir, (string) $data['ts']);

        return ApiResponse::ok(['draft' => $draft], (string) $this->request->traceId);
    }

    public function activate(string $dir): Response
    {
        return ApiResponse::ok($this->themeDesignService->activate($dir), (string) $this->request->traceId);
    }

    public function preview(string $dir): Response
    {
        $path = $this->request->get('path', '/');

        return ApiResponse::ok($this->themeDesignService->previewLink($dir, is_string($path) ? $path : ''), (string) $this->request->traceId);
    }

    public function pageBuilderCatalog(string $dir): Response
    {
        return ApiResponse::ok($this->themeDesignService->pageBuilderCatalog($dir), (string) $this->request->traceId);
    }

    public function pageBuilderInitPage(string $dir): Response
    {
        $route = (string) $this->request->post('route', '');
        if (trim($route) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(
            $this->themeDesignService->initPage($dir, $route),
            (string) $this->request->traceId,
        );
    }
}
