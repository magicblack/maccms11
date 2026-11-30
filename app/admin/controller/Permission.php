<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\AdminPermissionCatalogService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台权限点目录：管理员编辑页的勾选树数据源，
 * 对应 v10 `Admin::info()` 读取 `admin/common/auth.php` 渲染的权限菜单。目录与名称在
 * {@see AdminPermissionCatalogService}。
 */
final class Permission extends BaseController
{
    public function __construct(App $app, private readonly AdminPermissionCatalogService $catalog)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        return ApiResponse::ok($this->catalog->catalog(), (string) $this->request->traceId);
    }
}
