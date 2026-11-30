<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\web\controller\Healthz;
use Closure;
use think\Request;
use think\Response;

/**
 * 存活探针短路：`GET|HEAD /healthz` 在全局中间件的最外层直接应答，不进入后面的任何中间件、
 * 不解析应用、不加载路由。
 *
 * 原先请求要先经过全局中间件（`InstallDirPrefix`、`ContentLangRouteMiddleware`、`AccessLogSampler`、
 * `RequestMetricsMiddleware`、`IpAccessGuard` 读 `config` 表与 Valkey）和 web 路由加载（插件路由查 `plugin` 表），
 * MySQL / Valkey 建连成功但不响应时探针要等满读超时（8 秒 / 3 秒），超过部署 healthcheck 的 5 秒。
 * 本类不读任何配置：探针不受维护模式、IP 限制、子目录前缀影响（维护模式本就豁免 `healthz`）。
 * 它必须排在 `config/middleware.php` 的 priority 第一位。
 */
final class HealthzShortCircuit
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD'], true) && trim($request->pathinfo(), '/') === 'healthz') {
            return Healthz::probeResponse();
        }

        return $next($request);
    }
}
