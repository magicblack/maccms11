<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\security\IpBlockService;
use app\common\service\security\ThrottleService;
use app\common\service\StatusPageService;
use app\common\util\ClientIp;
use app\common\util\IpTruncator;
use app\common\util\StatusPage;
use app\Request;
use Closure;
use think\App;
use think\exception\HttpResponseException;
use think\Response;

/**
 * 全局封禁/降速执行点（阶段 17「监控与安全」计划任务包 17D，取舍 5）。
 * 覆盖 web/api/admin 三个应用，注册在 `app\common\middleware\
 * RequestMetricsMiddleware` 之后（见 `app/middleware.php`）——本类会在
 * 命中封禁/降速时**在 `$next()` 之前**抛出 `ApiException`，让
 * `RequestMetricsMiddleware`/`AccessLogSampler` 仍然能读到最终状态码
 * （429/403）并计入各自的统计，不是"完全绕过"这两个既有中间件。
 *
 * **判定顺序**：
 * 1. 白名单命中 → 直接放行，不做任何后续检查（白名单代表"完全信任"，
 *    同时覆盖封禁与降速两者，见 `IpBlockService::isWhitelisted()`）。
 * 2. 降速标记命中（`ThrottleService`，由 `AnomalyDetector` 对读取类
 *    端点的异常写入）→ 429 `too_many_requests`，与请求方法无关——降速
 *    标记本身只在"读取类流量异常"时才会被打上，命中它已经隐含了
 *    "这是本来就该被限速的流量"，不需要再区分本次请求是读是写。
 * 3. 封禁按来源（`ip_block.source`）区分适用范围：
 *    - `auto`（自动封禁）：取舍 5「默认只对写入类端点生效」——仅当请求
 *      方法是写入类（POST/PUT/PATCH/DELETE）时才检查，读取类请求即便来自
 *      被封禁 IP 也不受影响（CDN 回源/健康检查等读取流量不会被封禁误伤，
 *      即使它们不在白名单里）；admin 应用同样生效（后台登录防爆破是 17D 的
 *      既定防线），但带有效后台 token 的请求豁免（，见 `isAuthenticatedAdmin()`；
 *      admin 应用里的降速同样豁免）；
 *    - `manual`（站长手动封禁，含 v10 `black_ip_list` 迁移而来）：，
 *      照 v10 `application/common/behavior/IpBlock.php`——命中即整站任意
 *      方法 403（GET/HEAD 也拦），但**不作用于 admin 应用**（v10
 *      `ENTRANCE === 'admin'` 一律放行的「救生索」：防站长封了自己的出口
 *      IP 之后进不了后台）。admin 应用用 `http->getName()` 判定，不用路径
 *      字符串前缀。
 *    同一 IP 同时命中两类时按「本次请求适用的来源集合」过滤后再取命中。
 *
 * **Valkey 故障语义**：`IpBlockService::isBlocked()`/
 * `ThrottleService::isThrottled()` 均在内部捕获 Valkey 异常并 fail-open
 * （返回"未命中"），本类不需要、也不应该再包一层 try/catch——见两者
 * 类文档的完整论证。
 */
final class IpAccessGuard
{
    /** @var array<int, string> */
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * 与 `app\ExceptionHandle::render()` 渲染失败信封的应用集合保持一致。
     *
     * @var array<int, string>
     */
    private const JSON_APPS = ['admin', 'api', 'openapi'];

    public function __construct(
        private readonly App $app,
        private readonly IpBlockService $ipBlockService,
        private readonly ThrottleService $throttleService,
        private readonly AdminAuthService $adminAuthService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->assertAllowed($request);

        return $next($request);
    }

    /**
     * 判定本次请求是否放行；不放行就抛（429 降速 / 403 封禁）。同一次请求只做一次（`$request->ipAccessChecked`）：
     * 旧入口 `api.php/*` 的应用级中间件先于本全局中间件运行并可能短路返回，所以
     * `app\api\middleware\LegacyEntryIpGuard` 会提前调一次，全局那次据此跳过。
     */
    public function assertAllowed(Request $request): void
    {
        if ($request->ipAccessChecked) {
            return;
        }

        $ip = ClientIp::resolve($request);

        // ：`security` 配置本请求只读这一次，挂在请求上给 `RequestMetricsMiddleware` 的异常访问打点复用
        $security                = $this->ipBlockService->securityConfig();
        $request->securityConfig = $security;
        /** @var array<int, string> $whitelist */
        $whitelist = $security['anomaly_ip_whitelist'] ?? [];

        if ($this->ipBlockService->isWhitelisted($ip, $whitelist)) {
            $request->ipAccessChecked = true;

            return;
        }

        // ：降速标记优先打在单个访客上（`ThrottleService::ipKey()`），段键是检测找不出达标单 IP 时的回退；一次 MGET 同时查两者。
        $appName = (string) $this->app->http->getName();
        if ($this->throttleService->isThrottledAny([ThrottleService::ipKey($ip), IpTruncator::truncateToCidr($ip)]) && !$this->isAuthenticatedAdmin($request, $appName)) {
            // ：同下面的封禁分支——web 应用里 `ApiException` 会被渲染成 500 错误页，降速应是 429。
            if (in_array($appName, self::JSON_APPS, true)) {
                throw new ApiException(ErrorCode::TooManyRequests);
            }

            $retryAfter = (int) ($security['anomaly_throttle_duration_seconds'] ?? 0);
            throw new HttpResponseException($this->webStatusPage($request, 429, $retryAfter > 0 ? $retryAfter : null));
        }

        $isWrite = in_array(strtoupper($request->method()), self::WRITE_METHODS, true);

        // 本次请求适用的封禁来源：manual 拦所有方法但 admin 应用豁免；auto 只拦写请求（admin 也生效）。
        $sources = [];
        if ($appName !== 'admin') {
            $sources[] = 'manual';
        }
        if ($isWrite) {
            $sources[] = 'auto';
        }

        if ($sources !== [] && $this->ipBlockService->isBlocked($ip, $sources) !== null && !$this->isAuthenticatedAdmin($request, $appName)) {
            // 纯 JSON 应用（`ExceptionHandle::render()` 套失败信封的那几个）抛 `ApiException`；web 应用的
            // 异常会被渲染成 500 的 HTML 错误页，整站 403 出前台状态页。
            if (in_array($appName, self::JSON_APPS, true)) {
                throw new ApiException(ErrorCode::IpBlocked);
            }

            throw new HttpResponseException($this->webStatusPage($request, 403));
        }

        $request->ipAccessChecked = true;
    }

    /**
     * ：admin 应用里带有效后台 token 的请求不受降速与 `auto` 封禁影响（v10 `IpBlock.php` 对后台入口一律放行）。
     * `auto` 在后台本意是挡登录爆破——那些请求没有 token，照旧被拦；已登录站长被误封（同网段流量、检测误判）时仍能保存、
     * 解封自己、改白名单。只在已命中时才解析 token（正常请求不多一次 Valkey 读）；结果缓存在请求上，`AdminAuth` 不会重复续期。
     */
    private function isAuthenticatedAdmin(Request $request, string $appName): bool
    {
        return $appName === 'admin' && $this->adminAuthService->resolveRequestAdmin($request) !== null;
    }

    /**
     * ：web 前台被降速 / 封禁时的状态页（原先是空白页）。用零依赖版 {@see StatusPage::fallback()}：被限流的请求上
     * 不再为渲染页面触发库或 Valkey 调用，避免限流期间放大负载。
     */
    private function webStatusPage(Request $request, int $status, ?int $retryAfter = null): Response
    {
        $html = StatusPage::fallback($status, StatusPageService::traceId($request), $request->pathinfo(), $retryAfter);

        return StatusPage::response($status, $html, $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : []);
    }
}
