<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\security\IntegrityScanService;
use app\common\service\security\SecurityCheckupService;
use app\common\util\ApiResponse;
use app\common\validate\AdminSafetyFixValidate;
use think\App;
use think\Response;

/**
 * 后台安全巡检三页（阶段 18「安全巡检」计划任务包 18K-A，对应 v10
 * `Safety` 控制器的 `checkup()`/`fix()`/`file()` 三个只读/半自动动作；
 * v10 `data()`——DB 挂马扫描与清洗——是独立且破坏性的 18K-B，不在本包，
 * 见 「为什么不能照搬」）。
 *
 * 业务逻辑全部在 `SecurityCheckupService`/`IntegrityScanService`/
 * `IntegrityManifestService`，本控制器只做「校验形状 → 调用 Service →
 * 出参」。
 *
 * **权限点复用阶段 17D 已建立的 `security.read`/`security.update`**
 * （`IpBlock`/`AccessAnomaly` 路由已用，见 `app/admin/route/route.php`
 * "IP 封禁与异常访问检测事件"一段），不新开 `safety.*` 命名空间——本包
 * 与 17D 同属"监控与安全"阶段，安全体检报告/一键修复/文件完整性比对与
 * IP 封禁、异常事件是同一个信任层级的运维动作，另开一套权限点只会让
 * 站长在权限管理页面多看到一组含义高度重叠的选项。只读端点（体检报告、
 * 完整性结果查询）用 `security.read`；写入/触发类端点（一键修复、发起
 * 完整性扫描——扫描虽然只读本地文件，但会创建任务行、消耗队列资源，
 * 与 12D `POST /admin/database/backups` 用 `database.backup` 而非
 * `.read` 是同一个"触发类动作用写权限"的口径）用 `security.update`。
 */
final class Safety extends BaseController
{
    public function __construct(
        App $app,
        private readonly SecurityCheckupService $checkupService,
        private readonly IntegrityScanService $scanService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /admin/safety/checkup`：结构化安全体检报告。
     */
    public function checkup(): Response
    {
        $items = $this->checkupService->report($this->request->scheme());

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/safety/checkup/fix`：白名单内的一键修复，`action` 不在
     * 白名单一律 422（含"确实是已知检查项但不可自动修"的情形，见
     * `SecurityCheckupService` 类文档）。
     */
    public function fix(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminSafetyFixValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->checkupService->fix((string) $data['action'], (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/safety/integrity/scan`：登记一次文件完整性异步比对
     * 任务，真正的遍历/哈希在队列 `integrity.scan`
     * （{@see \app\common\job\Integrity\ScanJob}）。清单尚未生成时 422
     * `integrity_manifest_missing`；已有扫描在进行时 422
     * `integrity_scan_already_running`。
     */
    public function integrityScan(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->scanService->trigger((int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `GET /admin/safety/integrity`：最近一次扫描结果（含 modified/
     * missing/extra 三类差异明细）；从未扫描过时 `status=never_scanned`，
     * `manifest_available` 仍如实反映清单是否已生成。
     */
    public function integrity(): Response
    {
        return ApiResponse::ok($this->scanService->latest(), (string) $this->request->traceId);
    }
}
