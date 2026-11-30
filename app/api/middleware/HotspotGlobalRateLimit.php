<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\service\ApiGlobalRateLimit;
use app\Request;
use Closure;
use think\Response;

/**
 * 搜索热点接口的全站令牌预算：`GET /api/search`、`/api/search/suggest`、
 * `/api/search/hot` 三条路由共用 `SCOPE_HOTSPOT`。
 *
 * `POST /api/events` 自  起走独立的 `EventsGlobalRateLimit`（`SCOPE_EVENTS`），
 * 不再与本桶互相挤占。
 *
 * 只做「调 Service → 超限由 `ApiException` 转 429」，不含业务逻辑。放在中间件而不是
 * 各自 Controller：三条路由由 `Search` 控制器分发，中间件仍是唯一不会漏挂的位置；且
 * 预算判定发生在入参校验之前，洪峰时不必先解析请求体再拒绝。
 *
 * 具体口径（每个 scope 一个全站桶、fail-open、`api_global_rate_max=0` 关闭）见
 * `app\common\service\ApiGlobalRateLimit` 类文档。
 */
final class HotspotGlobalRateLimit
{
    public function __construct(private readonly ApiGlobalRateLimit $limit)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->limit->assertAllowed(ApiGlobalRateLimit::SCOPE_HOTSPOT);

        return $next($request);
    }
}
