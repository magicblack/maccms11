<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\database\BackupTaskService;
use app\common\service\database\DatabaseMaintainService;
use app\common\service\database\DatabaseSqlService;
use app\common\service\database\DatabaseTablesService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\util\IpTruncator;
use app\common\validate\AdminDatabaseMaintainValidate;
use app\common\validate\AdminDatabaseRestoreValidate;
use app\common\validate\AdminDatabaseSqlValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台数据库管理（`docs/contracts/admin-database.md`，阶段 12「后台管理
 * 全集」计划任务包 12D）：表清单、表级维护动作、备份/还原任务登记与
 * 查询。业务逻辑全部在 `app\common\service\database\*`，本控制器只做
 * 「校验形状 → 调用 Service → 出参」。
 *
 * 权限点：只读 `database.read`；维护 `database.maintain`；备份的创建/
 * 列表/详情/删除 `database.backup`（详情复用 `database.read`，见路由）；
 * 还原是独立且危险度最高的权限点 `database.restore`，不与备份共用。
 *
 * 「执行 SQL 语句」（`sql()`/`sqlLogs()`，，作者裁定 14）**不走权限点**：路由只挂 `AdminAuth`，控制器内判定
 * 超级管理员（`hasPermission('*')`），否则 403——同 `Config` 控制器对 `legacy.datafilter_*` 的先例，不新增权限点，
 * 避免子管理员被授予这个等于数据库完整提权面的入口。
 */
final class Database extends BaseController
{
    public function __construct(
        App $app,
        private readonly DatabaseTablesService $tablesService,
        private readonly DatabaseMaintainService $maintainService,
        private readonly BackupTaskService $backupTaskService,
        private readonly DatabaseSqlService $sqlService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /admin/database/tables`：表清单 + 行数 + 占用空间。
     */
    public function tables(): Response
    {
        return ApiResponse::ok(['items' => $this->tablesService->list()], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/database/columns?table=`：任意合法表的完整列信息。
     */
    public function columns(): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, ['table' => true]) !== [] || !isset($query['table']) || !is_string($query['table']) || $query['table'] === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['items' => $this->tablesService->columns($query['table'])], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/database/maintain`：白名单动作（optimize/repair/
     * analyze）+ 表名校验（v11 取舍 1：本端点不接受 SQL 片段；任意 SQL
     * 见 `sql()`）。
     */
    public function maintain(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminDatabaseMaintainValidate::class);

        // ：路由放行了 `database.maintain|database.optimize|database.repair`；只持有细点的（v10 的优化、修复
        // 是两个独立权限）只能做自己那一种，`analyze` 只有 `database.maintain` 能做。
        $admin  = $this->request->authUser;
        $action = (string) $data['action'];
        if (!$admin instanceof Admin || !($admin->hasPermission('database.maintain') || (in_array($action, ['optimize', 'repair'], true) && $admin->hasPermission('database.' . $action)))) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        $result = $this->maintainService->run($action, (string) $data['table']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/database/backups`：登记一次备份任务，返回任务 id，
     * 真正的导出在队列 `db.backup` 里异步执行（v11 取舍 2/3）。
     */
    public function createBackup(): Response
    {
        // ：可选 `tables`（字符串数组，缺省/空 = 全部），表名校验在 Service。
        $data   = (array) $this->request->post();
        $tables = $data['tables'] ?? null;
        if ($tables !== null && (!is_array($tables) || !array_is_list($tables) || array_filter($tables, 'is_string') !== $tables)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->backupTaskService->registerBackup($tables), (string) $this->request->traceId, 201);
    }

    /**
     * `GET /admin/database/backups`：备份任务列表（分页）。
     */
    public function listBackups(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->backupTaskService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `GET /admin/database/backups/{id}`：任务详情/进度——`id` 既可能是
     * 备份任务，也可能是还原任务（两者共用 `db_backup_task` 同一张状态机
     * 表，见 `docs/contracts/admin-database.md`），响应体 `type` 字段区分。
     */
    public function show(int $id): Response
    {
        return ApiResponse::ok($this->backupTaskService->detail($id), (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/database/backups/{id}`：仅允许删除已结束（非
     * running）的备份任务，一并删除对象存储里的产物。
     */
    public function destroy(int $id): Response
    {
        $this->backupTaskService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/database/backups/{id}/restore`：还原是破坏性操作，
     * 请求体必须带上目标备份的校验和（v11 取舍 4），且服务层会先自动
     * 生成一份当前状态的预备份才真正执行还原（`RestoreJob`）。
     */
    public function restore(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminDatabaseRestoreValidate::class);

        $result = $this->backupTaskService->requestRestore($id, (string) $data['checksum']);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `POST /admin/database/sql`：执行一条 SQL（v10 `Database::sql()`）。仅超级管理员；请求体只接受 `password`
     * （当前管理员密码，二次确认）与 `sql`；其余键 422。语句全文写 `db_sql_log`，见 `DatabaseSqlService`。
     */
    public function sql(): Response
    {
        $admin = $this->requireSuperAdmin();

        $data = (array) $this->request->post();
        if (array_diff_key($data, ['password' => true, 'sql' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, AdminDatabaseSqlValidate::class);

        $sql = (string) $data['sql'];
        if (strlen($sql) > DatabaseSqlService::MAX_STATEMENT_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->sqlService->execute($admin, (string) $data['password'], $sql, IpTruncator::truncate(ClientIp::resolve($this->request)));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/database/sql-logs`：SQL 执行审计（分页，倒序，含语句全文）。仅超级管理员；未知查询键 422。
     */
    public function sqlLogs(): Response
    {
        $this->requireSuperAdmin();

        $query = (array) $this->request->get();
        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->sqlService->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * 超级管理员判定：`auth` 含通配 `*`（同 `Config` 控制器对 `legacy.datafilter_*` 的先例）。
     */
    private function requireSuperAdmin(): Admin
    {
        $admin = $this->request->authUser;

        if (!$admin instanceof Admin || !$admin->hasPermission('*')) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        return $admin;
    }
}
