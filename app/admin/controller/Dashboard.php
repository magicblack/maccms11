<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\dashboard\DashboardSummaryService;
use app\common\service\dashboard\DashboardTrendsService;
use app\common\service\dashboard\DashboardWelcomeService;
use app\common\util\ApiResponse;
use app\common\validate\AdminDashboardTrendsValidate;
use think\App;
use think\Response;

/**
 * 后台仪表板（docs/contracts/openapi.yaml admin-dashboard 标签，阶段 12
 * 「后台管理全集」计划任务包 12B），`summary` 要求权限点 `dashboard.read`，`trends`/`welcome` 只要登录。只做「调用
 * Service → 出参」（规范新铁律 2），只读 Valkey 缓存，不在请求内做任何
 * 统计计算——见 `DashboardSummaryService` 类文档。趋势聚合（，
 * HM-3）见 `DashboardTrendsService` 类文档：同样只读 Valkey 快照、按
 * `days` 截取。
 */
final class Dashboard extends BaseController
{
    public function __construct(
        App $app,
        private readonly DashboardSummaryService $dashboardSummaryService,
        private readonly DashboardTrendsService $dashboardTrendsService,
        private readonly DashboardWelcomeService $dashboardWelcomeService,
    ) {
        parent::__construct($app);
    }

    public function summary(): Response
    {
        return ApiResponse::ok($this->dashboardSummaryService->summary(), (string) $this->request->traceId);
    }

    /** `GET /admin/dashboard/trends`。 */
    public function trends(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminDashboardTrendsValidate::class);
        self::assertKnownKeys($query, ['days']);

        $days = 7;
        if (array_key_exists('days', $query) && $query['days'] !== '') {
            $days = (int) $query['days'];
        }

        return ApiResponse::ok($this->dashboardTrendsService->trends($days), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/dashboard/welcome`：欢迎页卡片与访问、蜘蛛趋势，见 DashboardWelcomeService。
     */
    public function welcome(): Response
    {
        $query = $this->request->get();
        self::assertKnownKeys($query, ['from', 'to']);
        $from = self::dateParam($query, 'from');
        $to   = self::dateParam($query, 'to');

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok($this->dashboardWelcomeService->welcome($admin, $from, $to), (string) $this->request->traceId);
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function dateParam(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     *
     * @throws ApiException validation_failed
     */
    private static function assertKnownKeys(array $query, array $allowedKeys): void
    {
        $allowed = array_fill_keys($allowedKeys, true);
        if (array_diff_key($query, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
