<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\monitor\AbnormalAccessQueryService;
use app\common\service\monitor\MonitorCapabilityService;
use app\common\service\monitor\MonitorCronTokenService;
use app\common\service\monitor\MonitorHeartbeatService;
use app\common\service\monitor\MonitorLiveService;
use app\common\util\ApiResponse;
use app\common\validate\AdminMonitorAccessValidate;
use think\App;
use think\Response;

/**
 * 后台监控只读端点（阶段 18「部署编排」计划任务包 18S，前端缺口 #13）。
 * 权限点 `monitor.read`。监控参数读写走既有通用配置通道
 * `GET/PUT /admin/config/monitor`（`Config` 控制器），本控制器只负责
 * 心跳状态，不与配置读写混在一起——心跳是运行时状态（Valkey），配置是
 * 站长可调参数（`config` 表），两者存储介质与语义都不同。
 */
final class Monitor extends BaseController
{
    public function __construct(
        App $app,
        private readonly MonitorHeartbeatService $monitorHeartbeatService,
        private readonly AbnormalAccessQueryService $abnormalAccessQueryService,
        private readonly MonitorCapabilityService $monitorCapabilityService,
        private readonly MonitorLiveService $monitorLiveService,
        private readonly MonitorCronTokenService $monitorCronTokenService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /admin/monitor/heartbeat`：只读，Valkey 不可用时返回
     * `last_heartbeat_at=null, alive=null`，不报 5xx。
     */
    public function heartbeat(): Response
    {
        return ApiResponse::ok($this->monitorHeartbeatService->status(), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/monitor/access`：异常访问按 IP 汇总。
     */
    public function access(): Response
    {
        $query = (array) $this->request->get();
        if (array_diff_key($query, ['hours' => true, 'level' => true, 'page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($query, AdminMonitorAccessValidate::class);

        $result = $this->abnormalAccessQueryService->list(
            (int) ($query['hours'] ?? 24),
            array_key_exists('level', $query) && $query['level'] !== '' ? (int) $query['level'] : null,
            (int) ($query['page'] ?? 1),
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /admin/monitor/capabilities`：取不到的指标与原因，Valkey 不可用时返回空表，不报 5xx。
     */
    public function capabilities(): Response
    {
        return ApiResponse::ok($this->monitorCapabilityService->read(), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/monitor/live`：实时面板聚合，5 秒共享缓存，照 v10 `Monitor::live()`。
     */
    public function live(): Response
    {
        return ApiResponse::ok($this->monitorLiveService->live(), (string) $this->request->traceId);
    }

    /**
     * `GET /admin/monitor/cron-status`：cron 地址与 v10 形状的心跳（v10 首页与设置页渲染时给的值）。
     */
    public function cronStatus(): Response
    {
        return ApiResponse::ok($this->monitorCronTokenService->status(), (string) $this->request->traceId);
    }

    /**
     * `POST /admin/monitor/cron-token/reset`：重新生成 cron 令牌，返回新令牌与 cron 地址，照 v10 `Monitor::cron_token_reset()`。
     */
    public function cronTokenReset(): Response
    {
        return ApiResponse::ok($this->monitorCronTokenService->reset(), (string) $this->request->traceId);
    }
}
