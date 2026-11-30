<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\service\legacyapi\LegacyPaymentApiService;
use app\common\util\LegacyPathinfo;
use app\Request;
use Closure;
use think\App;
use think\Response;

/**
 * v10 支付回调旧地址 `index.php/payment/notify[/pay_type/<驱动>]` 的认领与分发。
 *
 * v10 六个支付驱动下单时把 `notify_url`（多数也把 `return_url`）写成 `<站点>/index.php/payment/notify/pay_type/<驱动>`
 * （`application/common/extend/pay/Alipay.php:19-20` 等）。切换到 v11 前生成、切换后才付款的订单，网关回调的就是
 * 这个地址；部分站长也把它直接配在网关商户后台。v10 该地址落到 `index` 模块 `Payment::notify()`
 * （`application/index/controller/Payment.php:14-41`），与 `api.php/payment/notify` 调的是同一个驱动 `notify()`。
 * 本类因此**直接调用** {@see LegacyPaymentApiService::handle()} 的 `notify`——与 `api.php/payment/notify` 同一个方法
 * （验签、金额、状态、幂等全在 `OrderService::handleNotify()`），不 301（网关不跟随跳转），不另写一套。
 * GET（浏览器 `return_url` 回跳）与 POST 都接：本类是应用中间件，在路由之前短路，不受 `Route::miss(..., 'get')` 限制。
 *
 * **按原始 URI 判断**（`$request->url()`）：nginx 把整条 `/index.php/...` 作为 PATH_INFO 交给应用，FrankenPHP 的
 * `php_server` 却按 `.php` 切掉了 `index.php`，两种运行时下 `pathinfo()` 不同，原始 URI 相同（同
 * `LegacyApiRoute::parse()` 的做法）。前缀必须是字面量 `index.php/`（v10 驱动写死的分隔符，与
 * `legacy.pathinfo_depr` 无关，同 `LegacyIndexLinkResolver`）；不是这个前缀的请求只做一次字符串比较就放行。
 *
 * **分段照 ThinkPHP 5**：剥 URL 后缀（`legacy.url_html_suffix`），`legacy.pathinfo_depr` 与 `/` 都当分隔符
 * （v10 `thinkphp/library/think/Route.php:1225` 先把 depr 换成 `|`，`:1283` 再把 `|` 换回 `/`、按 `/` 切段——
 * 站长改过分隔符时，网关照驱动写死的 `/` 回调依然能被解析）；控制器、动作转小写（`url_convert`）后恰好是
 * `payment`、`notify` 才认领；其后的分段两两配对成参数，与查询串、表单合并，路径参数优先
 * （同 `app\api\middleware\LegacyApiPhpDispatch::applyPathParams()`）。
 *
 * **在 web 中间件栈里的位置**（`app/web/middleware.php`）：
 * - 排在 `MainlandIpLimit`、`MaintenanceMode`、`BrowserJumpGuard` 之后：v10 `index` 控制器的 `Base` 构造函数依次
 *   `check_ip_limit()`、`check_site_status()`、`check_browser_jump()`（`application/index/controller/Base.php:15-18`），
 *   对这个地址同样生效——关站期间回调得到关闭页、不入账，网关稍后重试；
 * - 排在 `PcWapSwitch` 之前：手机域名 302 是 v11 才有的（v10 `Init` 行为不跳转），回调不能被 302；
 * - 排在 `XssInputFilter` 之前：回调原文要原样验签，在它之前短路，清洗根本不执行。
 */
final class LegacyIndexPaymentNotify
{
    private const LITERAL_PREFIX = 'index.php/';

    public function __construct(
        private readonly App $app,
        private readonly LegacyPathinfo $pathinfo,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        if (!str_starts_with($path, self::LITERAL_PREFIX)) {
            return $next($request);
        }

        $segments = $this->segments(substr($path, strlen(self::LITERAL_PREFIX)));
        if (count($segments) < 2 || strtolower($segments[0]) !== 'payment' || strtolower($segments[1]) !== 'notify') {
            return $next($request);
        }

        $pairs = $this->pathinfo->pairs(array_slice($segments, 2));
        if ($pairs !== []) {
            $merged  = array_merge((array) $request->get(), (array) $request->post(), $pairs);
            $request = $request->withGet($merged)->withPost($merged);
        }

        return $this->app->make(LegacyPaymentApiService::class)->handle('notify', $request);
    }

    /**
     * @return array<int, string>
     */
    private function segments(string $rest): array
    {
        $depr = $this->pathinfo->depr();
        $rest = $this->pathinfo->stripSuffix(trim($rest, '/' . $depr));
        $rest = trim(str_replace($depr, '/', $rest), '/');

        return $rest === '' ? [] : explode('/', $rest);
    }
}
