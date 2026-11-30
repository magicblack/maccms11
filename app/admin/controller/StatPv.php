<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\StatPvAdminService;
use app\common\util\ApiResponse;
use app\common\validate\AdminStatPvListValidate;
use think\App;
use think\Response;

/**
 * 后台 PV 埋点明细只读列表。权限点 `analytics.read`，
 * 只读 `stat_pv`。这是相对 `admin-analytics`「不扫明细」的明确只读例外，
 * 强制带时间窗（都缺省时默认「今日」，跨度上限 31 天）。业务逻辑全部在
 * `app\common\service\StatPvAdminService`；本控制器只做「校验形状 → 调
 * Service → 出参」。
 */
final class StatPv extends BaseController
{
    public function __construct(App $app, private readonly StatPvAdminService $statPvAdminService)
    {
        parent::__construct($app);
    }

    /** `GET /admin/stat-pv` */
    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminStatPvListValidate::class);

        $result = $this->statPvAdminService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
