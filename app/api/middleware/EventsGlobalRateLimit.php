<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\service\ApiGlobalRateLimit;
use app\Request;
use Closure;
use think\Response;

/**
 * `POST /api/events` 的独立全站令牌预算。
 *
 * 埋点洪峰与搜索流量是两种负载，共用 #1841 的 `SCOPE_HOTSPOT` 桶时，埋点能把搜索
 * 一起顶到 429（生产 2026-11-10 排查，见 `ApiGlobalRateLimit` 类文档）。本中间件只
 * 消费 `SCOPE_EVENTS`（`config.analytics.global_rate_max` / `global_rate_window_sec`，
 * 出厂 60000 / 60 秒），只做「调 Service → 超限由 `ApiException` 转 429」，不含业务
 * 逻辑；按 IP/访客的双维度限频仍在 `AnalyticsIngestService::guardRate()` 里。
 */
final class EventsGlobalRateLimit
{
    public function __construct(private readonly ApiGlobalRateLimit $limit)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->limit->assertAllowed(ApiGlobalRateLimit::SCOPE_EVENTS);

        return $next($request);
    }
}
