<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\template\TemplateDeleteService;
use app\common\service\template\TemplatePackageService;
use app\common\service\TemplateService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 可用模板清单（docs/contracts/openapi.yaml admin-template 标签，阶段 12
 * 「后台管理全集」计划任务包 12G「模板与页面配置」，只出契约 + 最小后端
 * 支撑）。权限点 `template.read`。当前生效模板的读写复用既有通用
 * `GET/PUT /admin/config/template`（`app\admin\controller\Config`，权限点
 * `config.read`/`config.update`），本控制器只负责「有哪些模板可选」。
 *
 * 只做「入参校验 → 调用 Service → 出参」，清单来源与白名单校验全部在
 * `app\common\service\TemplateService`/`TemplateListService`，见
 * `docs/contracts/admin-template.md`。
 */
final class Template extends BaseController
{
    public function __construct(
        App $app,
        private readonly TemplateService $templateService,
        private readonly TemplateDeleteService $templateDeleteService,
        private readonly TemplatePackageService $templatePackageService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        return ApiResponse::ok(['items' => $this->templateService->list()], (string) $this->request->traceId);
    }

    /** ：删除整个模板包（权限点 `template.delete`），拒绝条件见 `TemplateDeleteService`。 */
    public function destroy(string $dir): Response
    {
        return ApiResponse::ok($this->templateDeleteService->delete($dir), (string) $this->request->traceId);
    }

    /**  / #1964：内建包恢复为内建版本（权限点 `template.file.write`），规则见 `TemplatePackageService::restoreBuiltin()`。 */
    public function restoreBuiltin(string $dir): Response
    {
        return ApiResponse::ok($this->templatePackageService->restoreBuiltin($dir), (string) $this->request->traceId);
    }
}
