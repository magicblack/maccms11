<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\middleware\IpAccessGuard;
use app\Request;
use Closure;
use think\Response;

/**
 * 旧入口 `api.php/*` 的 IP 封禁/降速判定。
 *
 * `think\app\MultiApp` 是全局中间件队列里的第一个，它的 `app` 分组（`app/api/middleware.php`）先于
 * `app/middleware.php` 里的全局中间件运行；`LegacyApiPhpDispatch` 命中旧入口后短路返回，后面的全局
 * `IpAccessGuard` 根本没机会执行——被封 IP 可以照常调用旧入口的评论、弹幕、聊天室发送。本类排在
 * `LegacyApiPhpDispatch` 之前，对 `api.php` 前缀的请求提前跑一次同样的判定（`IpAccessGuard::assertAllowed()`，
 * 同一请求只做一次，全局那次据此跳过）。其它请求原样放行，仍由全局 `IpAccessGuard` 处理，行为零变化。
 *
 * 前缀判定只是「可能是旧入口」的宽判断（不重复 `LegacyApiPhpDispatch` 的完整解析）：多判进来的请求得到的是
 * 与全局守卫完全相同的结论，只是更早。
 */
final class LegacyEntryIpGuard
{
    private const LITERAL_PREFIX = 'api.php';

    public function __construct(private readonly IpAccessGuard $guard)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');

        if (str_starts_with($path, self::LITERAL_PREFIX)) {
            $this->guard->assertAllowed($request);
        }

        return $next($request);
    }
}
