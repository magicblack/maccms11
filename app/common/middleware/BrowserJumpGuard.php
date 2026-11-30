<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\BrowserJumpService;
use app\Request;
use Closure;
use think\Response;

/**
 * 微信 / QQ 内置浏览器引导页。
 * 判定与页面在 {@see BrowserJumpService}，本类只做「读开关 → 判 UA → 返回引导页或放行」。
 *
 * 只挂 web 应用，排在 `MaintenanceMode` 之后（v10 构造函数里 `check_site_status()` 先于 `check_browser_jump()`，
 * 维护页 503 优先）、`PcWapSwitch` 之前。
 *
 * 豁免（精确路径，`$request->pathinfo()` 去掉两端斜杠后）：
 * - `pwa/manifest.json`、`pwa/sw.js`、`pwa/offline`：v10 `Pwa` 控制器把 `check_browser_jump()` 覆写为空；
 * - `healthz`：v11 专有的存活探针，与维护模式同口径；
 * - `player/{file}`：v10 的播放器脚本是 Web 服务器直出的静态文件、不经 PHP，所以 v10 不受影响。
 * 其余 web 页面都对应 v10 的 `Base` 子类，需要引导。v10 不区分请求方法，这里也不区分。
 *
 * 引导页不得被共享缓存留存（v11 前面有 CDN 与页面缓存，留存会让普通浏览器读到引导页），响应带
 * `Cache-Control: no-store` 与 `Vary: User-Agent`——v10 没有这两个头，是 v11 架构带来的必要补充，页面内容与 v10 一致。
 * 本类在控制器之前短路，所以引导页天然不进、也不读页面缓存（v10 `All::load_page_cache` 里「开关开启时首页不读缓存」
 * 的保险在这里无需对应改动）。
 */
final class BrowserJumpGuard
{
    private const EXEMPT_PATHS = ['pwa/manifest.json', 'pwa/sw.js', 'pwa/offline', 'healthz'];

    private const EXEMPT_PREFIX = 'player/';

    public function __construct(private readonly BrowserJumpService $service)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->service->enabled()) {
            return $next($request);
        }

        $path = trim((string) $request->pathinfo(), '/');
        if (in_array($path, self::EXEMPT_PATHS, true) || str_starts_with($path, self::EXEMPT_PREFIX)) {
            return $next($request);
        }

        $userAgent = $request->header('User-Agent');
        $userAgent = is_string($userAgent) ? $userAgent : '';
        if (!BrowserJumpService::isGuidedAgent($userAgent)) {
            return $next($request);
        }

        return response($this->service->renderPage($request->url(true), $userAgent, $this->service->resolveLang($path)), 200, [
            'Cache-Control' => 'no-store',
            'Vary'          => 'User-Agent',
        ], 'html');
    }
}
