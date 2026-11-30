<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\exception\ApiException;
use app\common\service\security\AntiScrapeService;
use app\common\util\ClientIp;
use app\Request;
use Closure;
use think\Response;

/**
 * 防爬虫限频入口，只挂在 API 应用（原生 `/api/*` 与旧入口 `api.php/*`
 * 共用这条中间件栈），排在维护模式之后、旧入口分发器之前。开关全部默认关闭，关闭时 `AntiScrapeService` 读一次配置就返回，
 * 不触达 Valkey。规则见 {@see AntiScrapeService}。
 */
final class AntiScrape
{
    public function __construct(private readonly AntiScrapeService $antiScrape)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // 参数改成惰性读取，且不用 `$request->param()`：它会把合并结果缓存进请求对象，旧入口分发器后面才写入的
        // 路径参数（`pass/xxx`、`type_id/N` 等）就进不了缓存了；这里只读 GET 与 POST，且仅在需要判定「搜索型」时才读。
        try {
            $this->antiScrape->assertAllowed(
                ClientIp::resolve($request),
                (string) $request->pathinfo(),
                static fn (): array => array_merge($request->get(), $request->post()),
            );
        } catch (ApiException $e) {
            // ：拦截计入异常访问的 `blk`（v10 `AntiScrape.php:164` 拦截时按 IP 打点）
            $request->antiScrapeBlocked = true;

            throw $e;
        }

        return $next($request);
    }
}
