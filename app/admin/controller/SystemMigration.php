<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\system\MigrationStatusService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 待执行的数据库迁移。仅超级管理员（`hasPermission('*')`，同 `database/sql`，不新增
 * 权限点，避免子管理员被授予），业务在 {@see MigrationStatusService}。
 */
final class SystemMigration extends BaseController
{
    public function __construct(App $app, private readonly MigrationStatusService $service)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $this->assertSuperAdmin();
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->service->status(), (string) $this->request->traceId);
    }

    public function run(): Response
    {
        $this->assertSuperAdmin();

        return ApiResponse::ok($this->service->enqueue(), (string) $this->request->traceId, 202);
    }

    private function assertSuperAdmin(): void
    {
        $admin = $this->request->authUser;
        if (!$admin instanceof Admin || !$admin->hasPermission('*')) {
            throw new ApiException(ErrorCode::Forbidden);
        }
    }
}
