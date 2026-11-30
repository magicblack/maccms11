<?php

declare(strict_types=1);

namespace app\web\middleware;

use Closure;
use think\middleware\SessionInit;
use think\Request;
use think\Response;

/**
 * 在框架 `SessionInit` 之上，让 PWA 的三个公共资源路径不触碰会话。
 *
 * `manifest.json` / `sw.js` / `offline` 是浏览器（及 Service Worker）自己拉取的、
 * 与访客身份无关的静态资源，响应必须可被 CDN / 浏览器缓存；框架的 `SessionInit` 会在
 * 每个 web 响应上下发 `PHPSESSID`，带 `Set-Cookie` 的响应既不该被共享缓存，
 * 也会让 Service Worker 的更新检查带上无意义的会话。所以这三个精确路径直接放行，
 * 不初始化会话、不下发 cookie；其它路径的行为与框架原版逐字相同（直接调父类）。
 *
 * `end()` 按当前请求路径同样放行：父类 `end()` 会 `session->save()`，在未初始化会话时
 * 会对一个空会话 id 做 `delete`，没有必要。这里不依赖实例字段记「本次是否跳过」，
 * 因为 `end()` 阶段框架可能重新构造中间件实例。
 */
class PwaSessionInit extends SessionInit
{
    /** 不使用会话的 web 路径（pathinfo，无前后斜杠），须与 MaintenanceMode::WEB_EXEMPT_PATHS 中的 PWA 三项一致。 */
    public const SESSIONLESS_PATHS = ['pwa/manifest.json', 'pwa/sw.js', 'pwa/offline'];

    public function handle(Request $request, Closure $next): Response
    {
        if (self::isSessionless($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }

    public function end(Response $response): void
    {
        if (self::isSessionless($this->app->request)) {
            return;
        }

        parent::end($response);
    }

    private static function isSessionless(Request $request): bool
    {
        return in_array(trim($request->pathinfo(), '/'), self::SESSIONLESS_PATHS, true);
    }
}
