<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\plugin\ThemeCompanionService;
use app\common\service\ThemeDisplayConfigService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台主题呈现层配置读写（阶段 19 任务包 P1-8，对齐总表 P1-8，设计
 *  §3.7/§4，
 * `docs/contracts/openapi.yaml` admin-config-display 标签）。
 *
 * 只做入参解析 → 调用 `ThemeDisplayConfigService` → 出参，全部校验/
 * 归一化在 Service（同 `app\admin\controller\Config` 的既定分工）。
 *
 * 不走既有通用 `GET/PUT /admin/config/{scope}` 路由——`ThemeDisplayConfigService`
 * 存的是 v10 `mctheme.php` 对应的嵌套/数组结构，与 `ConfigService::SCOPES`
 * 的扁平标量类型系统不兼容（设计 §3.7 已论证），因此本资源单独开一组
 * 端点、单独一套权限点（`theme_display.read`/`theme_display.update`）。
 */
final class ConfigDisplay extends BaseController
{
    public function __construct(
        App $app,
        private readonly ThemeDisplayConfigService $themeDisplayConfigService,
        private readonly ThemeCompanionService $themeCompanionService,
    ) {
        parent::__construct($app);
    }

    public function theme(): Response
    {
        $data = $this->themeDisplayConfigService->get();

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function updateTheme(): Response
    {
        $data = (array) $this->request->put();

        $updated = $this->themeDisplayConfigService->update($data);

        return ApiResponse::ok($updated, (string) $this->request->traceId);
    }

    /** 当前模板已启用的配套插件配置（只读聚合；保存仍走插件配置接口）。 */
    public function themeCompanions(): Response
    {
        $admin = $this->request->authUser;

        return ApiResponse::ok(
            $this->themeCompanionService->forAdmin($admin instanceof Admin ? $admin : null),
            (string) $this->request->traceId,
        );
    }
}
