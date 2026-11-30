<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\service\IpRegionService;
use app\common\util\ClientIp;
use app\Request;
use Closure;
use think\Response;
use Throwable;

/**
 * 整站大陆 IP 限制。
 *
 * `site.mainland_ip_limit`：0 不限（直接放行，不查库）；1 只允许大陆 IP——查不到省份（含境外、IPv6、内网地址）一律拦；
 * 2 不允许大陆 IP——查得到省份就拦。命中返回与维护模式同款的 503 关闭页（v10 `echo_site_closed()`：503、`no-store`，
 * 文案取站点关闭提示，v11 对应 `close_reason`）。IP 库抛任何异常一律放行（v10 `catch (\Exception)` 直接 return）。
 *
 * 只挂 web 应用（`app/web/middleware.php`）：v10 只在 `index` 应用的 `Base` 构造函数里调用，`api`/`admin` 不受影响。
 * 排在 {@see MaintenanceMode} 之前（v10 先 `check_ip_limit()` 后 `check_site_status()`）。
 *
 * **与 v10 的差异**：(类别 1) 探针 `GET /healthz` 豁免——它来自内网/编排系统，内网地址在「只允许大陆」下会被判成境外，
 * 不豁免会让探针失败、实例被误判不可用（v10 没有这个入口）；其余前台路径（含 PWA 三个地址，v10 `Pwa` 只覆写了站点状态检查）一律受限。
 */
final class MainlandIpLimit
{
    private const EXEMPT_PATHS = ['healthz'];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly IpRegionService $ipRegion,
        private readonly MaintenanceMode $maintenanceMode,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $site  = $this->configService->get('site');
        $limit = (int) $site['mainland_ip_limit'];
        if ($limit === 0 || in_array(trim((string) $request->pathinfo(), '/'), self::EXEMPT_PATHS, true)) {
            return $next($request);
        }

        try {
            $inMainland = $this->ipRegion->province(ClientIp::resolve($request)) !== '';
        } catch (Throwable) {
            return $next($request);
        }

        if (($limit === 1 && !$inMainland) || ($limit === 2 && $inMainland)) {
            return $this->maintenanceMode->closedPageResponse(trim((string) $site['close_reason']), (string) $request->pathinfo());
        }

        return $next($request);
    }
}
