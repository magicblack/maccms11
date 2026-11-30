<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\util\LegacyApiRoute;
use app\common\util\RequestXssSanitizer;
use app\Request;
use Closure;
use think\App;
use think\Response;

/**
 * 请求参数 XSS 清洗（阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤
 * 接线」，v10 `application/common/behavior/RequestSecurity.php`，原挂在
 * `app_init`、路由解析之前）。
 *
 * 挂在 web、api、admin 三个应用（各自 `middleware.php` 独立一行），属于
 * 各应用的 'app' 分组中间件，在路由匹配、任何路由级中间件（`AdminAuth`/
 * `UserAuth` 等）、控制器之前执行——`$request->param()` 尚未被任何调用方
 * 触发过（`think\Request::param()` 首次调用才会把 `get()`/`post()` 合并
 * 进 `$this->param` 并缓存），本类在这一步用 `withGet()`/`withPost()`
 * 原地替换 `$this->get`/`$this->post`，之后任何 `param()`/`get()`/`post()`
 * 调用读到的都是清洗后的值。
 *
 * ## 范围：只清洗 GET 查询串与表单 POST 参数
 *
 * 同 v10：不处理 PUT/PATCH/DELETE 请求体（`$request->put()`）、也不处理
 * JSON 请求体（`xss_skip_json=true` 时；本仓库绝大多数写接口是 JSON body
 * 的 PUT/POST，`think\Request::create()` 对 `Content-Type: application/json`
 * 的 POST 请求会把解析出的 JSON 写进 `$this->post`——见
 * `vendor/topthink/framework/src/think/Request.php` 第 274 行
 * `$request->post = $_POST ?: $inputData;`——因此"JSON body 的 POST"确实
 * 落在 `$this->post` 里，但 `skipJson` 分支会跳过它，不受本类影响）。
 * 这是计划原文明确的范围（"清洗 GET 与表单 POST 参数"），不是遗漏。
 *
 * ## 三个开关
 *
 * - `security.xss_input_filter_enabled`（默认 true）：总开关。
 * - `security.xss_filter_admin`（默认 false）：后台请求默认不清洗——后台
 *   富文本正文（`vod.content` 等）保存链路依赖原样接收 `<`/`&` 等字符，
 *   若被本类的黑名单规则改写会产生双重净化/内容失真；`HtmlSanitizer`
 *   （白名单式）已经是这些字段入库前唯一的净化层，见该类类文档。
 * - `security.xss_skip_json`（默认 true）：JSON 请求体不清洗，只清洗
 *   查询串，理由同上「范围」一节。
 *
 * ## 固定豁免：后台「执行 SQL 语句」
 *
 * `POST /admin/database/sql`的 `sql` 字段是要原样交给 MySQL 的语句：清洗规则会把 `online=1`
 * 里的 `on\w+=` 改写成 `data-blocked=1`、删掉字符串字面量里的 `<script>…</script>`，语句因此被悄悄改坏，
 * 而 `db_sql_log` 里记的又是被改写后的文本，审计就与站长真正提交的不一致。所以这一个精确路径不受上面三个开关影响，
 * 永远不清洗（不是前缀匹配）。该端点本身仅限超级管理员 + 二次密码，且 SQL 不会被渲染成 HTML，清洗对它没有防护价值。
 *
 * ## 固定豁免：支付网关回调
 *
 * api 的 `POST trade/pay/notify/<driver>` 与旧入口 `api.php/payment/notify[/...]` 在原始请求体为空时，都用
 * `post()`/`get()` 重新拼出验签原文（`Trade::notify()`、`LegacyPaymentApiService::rawNotifyBody()`）。签名是
 * 网关对逐字节原文算的，任何改写都让验签失败：RSA 签名的 base64 以 `==` 结尾，最后一段（最后一个 `+`/`/` 之后）
 * 恰好以 `on` 开头时（不分大小写，实测约 0.15%）会被 `on\w+=` 规则改成 `data-blocked=`，回调整体判
 * `pay_sign_invalid`，订单停在待支付。这些参数只用于验签和查单，不会渲染成 HTML，清洗没有防护价值，所以同样
 * 不受三个开关影响、永远不清洗。原生路径按 `trade/pay/notify/` 加驱动名（同路由 pattern `[a-z]{1,20}`）精确匹配；
 * 旧入口按 {@see LegacyApiRoute::parse()} 的结果判定（控制器 `payment`、动作恰好 `notify`，与
 * `LegacyPaymentApiService::handle()` 的分派条件一致），不是按 URL 前缀。
 */
final class XssInputFilter
{
    /** 固定不清洗的 admin 应用精确 pathinfo（剥掉应用名前缀、去掉两端斜杠后的形式）。 */
    private const ADMIN_EXEMPT_PATHS = ['database/sql'];

    /** api 应用支付回调的 pathinfo（同 `trade/pay/notify/:driver` 路由的 pattern）。 */
    private const API_PAY_NOTIFY_PATTERN = '#^trade/pay/notify/[a-z]{1,20}$#';

    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
        private readonly LegacyApiRoute $legacyApiRoute,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $security = $this->configService->get('security');

        if (!(bool) $security['xss_input_filter_enabled']) {
            return $next($request);
        }

        $appName = (string) $this->app->http->getName();
        if ($appName === 'admin' && !(bool) $security['xss_filter_admin']) {
            return $next($request);
        }

        if ($appName === 'admin' && in_array(trim((string) $request->pathinfo(), '/'), self::ADMIN_EXEMPT_PATHS, true)) {
            return $next($request);
        }

        if ($appName === 'api' && $this->isPayNotify($request)) {
            return $next($request);
        }

        /** @var array<int|string, mixed> $get */
        $get = $request->get(false);
        $request->withGet(RequestXssSanitizer::sanitizeArray($get));

        $skipJson = (bool) $security['xss_skip_json'];
        $isJson   = str_contains(strtolower($request->contentType()), 'application/json');

        if (!($skipJson && $isJson)) {
            /** @var array<int|string, mixed> $post */
            $post = $request->post(false);
            $request->withPost(RequestXssSanitizer::sanitizeArray($post));
        }

        return $next($request);
    }

    private function isPayNotify(Request $request): bool
    {
        if (preg_match(self::API_PAY_NOTIFY_PATTERN, trim((string) $request->pathinfo(), '/')) === 1) {
            return true;
        }

        $legacy = $this->legacyApiRoute->parse($request);

        return $legacy !== null && $legacy['controller'] === 'payment' && ($legacy['segments'][0] ?? null) === 'notify';
    }
}
