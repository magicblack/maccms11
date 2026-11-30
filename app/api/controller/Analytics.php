<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\analytics\AnalyticsIngestService;
use app\common\service\analytics\AnalyticsVisitor;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\AnalyticsEventsValidate;
use app\common\validate\AnalyticsPvValidate;
use think\App;
use think\Response;

/**
 * 埋点上报（docs/contracts/openapi.yaml api-analytics 标签，阶段 16
 * 「AI 与数据分析」计划任务包 16A）。只做「校验形状 → 调用 Service →
 * 出参」，业务规则全部在 `app\common\service\analytics\AnalyticsIngestService`
 * （白名单校验、限频、取舍 5/8 落地均在该类）。
 */
final class Analytics extends BaseController
{
    public function __construct(
        App $app,
        private readonly AnalyticsIngestService $analyticsService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function pv(): Response
    {
        $data = (array) $this->request->post();

        $allowed = ['session_id' => true, 'route' => true, 'content_ref' => true, 'source' => true];
        if (array_diff_key($data, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AnalyticsPvValidate::class);

        $ip      = ClientIp::resolve($this->request);
        $ua      = $this->resolveUserAgent();
        $pending = $this->request->cookie(AnalyticsIngestService::PENDING_COOKIE);
        $pending = is_string($pending) && $pending !== '' ? $pending : null;
        $result  = $this->analyticsService->recordPv($ip, $ua, $data, $this->visitor(), $pending, $this->request);

        $response = ApiResponse::ok($result, (string) $this->request->traceId);
        if ($pending !== null) {
            // 首访页面的待确认浏览只用一次（见 AnalyticsIngestService::pendingServerPv()）
            $response->cookie(AnalyticsIngestService::PENDING_COOKIE, '', ['expire' => -3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        }

        return $response;
    }

    /**
     * `POST /api/heartbeat`：访客在场时由前台 beacon 每 2 分钟上报，写一条 `stat_pv`（规则见 `AnalyticsIngestService::recordHeartbeat()`）。
     */
    public function heartbeat(): Response
    {
        $data = (array) $this->request->post();

        $allowed = ['session_id' => true, 'route' => true];
        if (array_diff_key($data, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AnalyticsPvValidate::class);

        $ip     = ClientIp::resolve($this->request);
        $ua     = $this->resolveUserAgent();
        $result = $this->analyticsService->recordHeartbeat($ip, $ua, $data, $this->visitor(), $this->request);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function events(): Response
    {
        $data = (array) $this->request->post();

        $allowed = ['session_id' => true, 'events' => true];
        if (array_diff_key($data, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AnalyticsEventsValidate::class);

        $ip     = ClientIp::resolve($this->request);
        $ua     = $this->resolveUserAgent();
        $result = $this->analyticsService->recordEvents($ip, $ua, $data, $this->visitor());

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `Request::header()` 的裸类型是 `array|string|null`（同一个头理论上可以
     * 出现多次），`User-Agent` 只会被浏览器/客户端发送一次，但仍需要防御性
     * 处理非字符串分支——不是本类自己生成的输入，不能假设它一定合法。
     */
    /**
     * ：访客取 Cookie `mac_ana_vid`（服务端页面采集种下，v10 同名）；会员只认 Bearer（`resolveRequestUser()`，API 不读登录 Cookie
     * 的既定口径），游客 0。
     */
    private function visitor(): AnalyticsVisitor
    {
        return new AnalyticsVisitor($this->request->cookie(AnalyticsVisitor::COOKIE), (int) ($this->userAuthService->resolveRequestUser($this->request)->id ?? 0));
    }

    private function resolveUserAgent(): string
    {
        $ua = $this->request->header('User-Agent');

        return is_string($ua) ? $ua : '';
    }
}
