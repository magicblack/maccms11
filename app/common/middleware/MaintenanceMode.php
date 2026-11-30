<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\StatusPageService;
use app\common\service\TemplateListService;
use app\common\util\HtmlSanitizer;
use app\common\util\LegacyApiRoute;
use app\common\util\StatusPage;
use app\common\util\StatusPageText;
use app\Request;
use Closure;
use think\App;
use think\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * 维护模式（阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」，
 * v10 `application/index/controller/Base.php::check_site_status()`/
 * `echo_site_closed()`、`application/api/controller/Base.php::__construct()`）。
 *
 * 只挂在 web、api 两个应用（`app/web/middleware.php`、
 * `app/api/middleware.php`），**不出现在 `app/admin/middleware.php`**——
 * 后台不受维护模式影响，站长打开维护模式后仍然要能登录后台把它关掉。
 *
 * ## 豁免路由（系统对系统入口，维护期间不能中断）
 *
 * - web `GET /healthz`：专用存活探针（`app\web\controller\Healthz`），
 *   维护期间若连健康检查都 503，会被误判为服务不可用而触发不必要的
 *   告警/重启。**`/`（首页）不豁免**——维护模式必须真的覆盖首页，这是
 *   本类阶段 19A 返工的直接原因：早期版本误把探针职责挂在 `/` 上，
 *   同时豁免了首页，与「开启维护模式后前台不可访问」的基本要求矛盾。
 * - web `GET /pwa/manifest.json`、`GET /pwa/sw.js`、`GET /pwa/offline`：v10 `Pwa` 控制器把
 *   `check_site_status()` 覆写为空，站点维护期间这三个地址仍须可访问——已安装的 PWA 在维护期仍要能更新 SW、取
 *   manifest，离线壳页本身就是给「连不上」的场景用的。三条都是精确路径，不是前缀。
 * - api `POST trade/pay/notify/:driver`：支付网关回调，维护期间丢弃会
 *   造成资金对不上账，且网关重试窗口有限。
 * - api `POST ingest/:type`：外部内容接收（`docs/contracts/openapi.yaml`
 *   `api-ingest` 标签），对端是采集/开放平台侧的系统，不是访问网站的
 *   真人访客，同支付回调一样不应被维护模式打断。
 * - api `GET captcha`、`GET admin-login-bg`：admin-ui 登录页走 **api 应用**
 *   的公开端点拉验证码图与背景图；admin 应用虽不受维护模式影响，但若这两
 *   条被 503，站长在 `admin_login_verify` 开启时无法完成登录去关维护——
 *   与「维护期间仍能进后台」矛盾。
 * - api `GET robots`：网关把各域名的 `/robots.txt` 改写到本端点。v10 的 `robots.txt` 是站点根目录的静态
 *   文件，由 Web 服务器直接返回、不经过 PHP，`site_status` 只在 PHP 控制器里检查，所以站点关闭期间 robots.txt 照常
 *   返回 200。不豁免的话，维护期间爬虫会收到 503，被当作整站禁抓，与 v10 不同。只豁免精确路径 `robots`，不加前缀。
 *
 * v10 另有「主题设计预览模式豁免」（后台预览草稿主题时绕过维护模式），
 * v11 对应的模板设计预览功能尚未落地（见计划 P1-15），本类暂不接入，
 * 留到该功能实现时再补一条豁免判断。
 *
 * ## 旧入口 `api.php/...`
 *
 * v10 的 `application/api/controller/Base.php:10-21` 构造函数里
 * `if($config['site_status'] == 0){ }` 是**空块**：没有任何输出或退出，API 控制器继续执行动作，
 * 所以 v10 关站期间 `api.php/...` 全部照常工作（开放供应、接收、定时任务、会员接口、微信回调…），
 * 只有前台页面（`index` 应用）显示关闭页。v11 对应：已被旧入口分发器认领的 `api.php/...` 路径
 * （{@see LegacyApiRoute::claims()}，含恰好 `api.php/wechat`）关站时放行；原生 `/api/*`
 * （含原生 `/api/wechat`）照旧拦截。**不能按「`api.php` 前缀」放行**：分发器对无法识别的
 * `api.php/<...>` 会 `$next` 落到同 pathinfo 的原生路由，按前缀放行等于让任何人用
 * `/api.php/<任意原生路径>` 绕过维护模式。
 *
 * （更正：本段此前写的「v10 `api\controller\Wechat` 继承 `Base`，其构造函数同样先检查维护模式、
 * 命中即 503」不符合 v10 源码——`Base` 对关站什么也不做。）
 *
 * ## 与页面缓存的交互
 *
 * 本类命中维护模式时**直接返回 503，不调用 `$next()`**——控制器代码
 * （含其内部可能存在的 `PageCacheService::get()`/`put()` 调用，阶段 14B/
 * 18U）因此根本不会被执行到。503 响应结构性地不可能被写入或读取页面
 * 缓存：即使将来某个 web 控制器在自己内部接了页面缓存读写，那段代码
 * 也在本中间件的 `$next()` 之后，维护模式开启时永远不会跑到那一步。
 * 不需要、也不应该在 `PageCacheService` 里另开一条判断"响应状态码是否
 * 为 503"的防御——判断点已经在更早、更可靠的位置。
 *
 * ## 读配置
 *
 * `ConfigService::get('site')`/`get('template')` 均走 Valkey 缓存
 * （`ConfigService` 类文档），不是每请求直查库。
 */
final class MaintenanceMode
{
    /**
     * web 应用豁免路径（`$request->pathinfo()` 剥掉应用名前缀、去掉两端
     * 斜杠后的形式）。
     *
     * @var array<int, string>
     */
    private const WEB_EXEMPT_PATHS = ['healthz', 'pwa/manifest.json', 'pwa/sw.js', 'pwa/offline'];

    /**
     * api 应用豁免的精确 pathinfo（维护期间仍需可达的公开端点）。
     *
     * @var array<int, string>
     */
    private const API_EXEMPT_PATHS = ['captcha', 'admin-login-bg', 'robots'];

    /**
     * api 应用豁免路径前缀（同上口径的 pathinfo）。
     *
     * @var array<int, string>
     */
    private const API_EXEMPT_PREFIXES = ['trade/pay/notify/', 'ingest/'];

    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
        private readonly TemplateListService $templateListService,
        private readonly LegacyApiRoute $legacyApiRoute,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $site = $this->configService->get('site');
        if (!(bool) $site['maintenance']) {
            return $next($request);
        }

        $appName = (string) $this->app->http->getName();
        $path    = trim((string) $request->pathinfo(), '/');

        if ($this->isExempt($appName, $path)) {
            return $next($request);
        }

        // （v10 `application/api/controller/Base.php:10-21`）：v10 关站时 API 不拦截（站点关闭分支是空块），
        // 旧入口 `api.php/...` 照常工作；只有前台页面显示关闭页。放行依据是「分发器认领」而不是 `api.php` 前缀，
        // 见 {@see LegacyApiRoute} 类文档（按前缀放行会让 `/api.php/<任意原生路径>` 绕过维护模式）。
        if ($appName === 'api' && $this->legacyApiRoute->claims($request)) {
            return $next($request);
        }

        $closeReason = trim((string) $site['close_reason']);

        if ($appName === 'api') {
            // 未显式指定 override 时，ExceptionHandle::render() 回落到
            // lang(ErrorCode::SiteMaintenance->messageKey())——即
            // error.site_maintenance 的本地化默认文案，与下面 web 分支
            // 共用同一份默认文案，不另开一个语言包 key。
            // ：关站说明在关闭页按 HTML 输出（v10），JSON 的 message 是纯文本，去掉标签
            $plain = trim(html_entity_decode(strip_tags($closeReason), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            throw new ApiException(ErrorCode::SiteMaintenance, $plain !== '' ? $plain : null);
        }

        return $this->closedPageResponse($closeReason, $path);
    }

    private function isExempt(string $appName, string $path): bool
    {
        if ($appName === 'web') {
            return in_array($path, self::WEB_EXEMPT_PATHS, true);
        }

        if ($appName === 'api') {
            if (in_array($path, self::API_EXEMPT_PATHS, true)) {
                return true;
            }

            foreach (self::API_EXEMPT_PREFIXES as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
            }

            return false;
        }

        // admin/openapi 等其它应用名不会走到这里（本类没有挂在这些应用的
        // 中间件配置里），防御性兜底：不认识的应用名一律不豁免。
        return false;
    }

    /**
     * 503 关闭页（维护模式与大陆 IP 限制共用，）。
     *
     * ：两个调用方都在路由之前，进程语言还是默认语言；`$path`（请求 pathinfo）首段是已启用的语言码时按该语言出文案。
     */
    public function closedPageResponse(string $closeReason, string $path = ''): Response
    {
        $langSet = StatusPageText::pathLang($path, (array) $this->configService->get('lang')['enabled']);
        $html    = StatusPageText::inLang($this->app->lang, $langSet, function () use ($closeReason): string {
            // ：v10 `public/close.html` 的 `{$close_tip}` 不转义，站长在关站说明里写 <br>、链接、QQ 群号。
            // v11 按 HTML 输出，但先经 HTMLPurifier 白名单（与影片正文同一份），去掉脚本、事件属性与 javascript: 链接；默认文案是语言包纯文本，照旧转义。
            $message = $closeReason !== ''
                ? HtmlSanitizer::purify($closeReason)
                : htmlspecialchars((string) lang(ErrorCode::SiteMaintenance->messageKey()), ENT_QUOTES, 'UTF-8');

            return $this->renderCloseTemplate($message) ?? $this->fallbackHtml($message);
        });

        return response($html, 503, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma'        => 'no-cache',
        ], 'html');
    }

    /**
     * 照 v10「先查当前主题有无对应模板，没有则用内置最简 HTML」：当前主题
     * 存在且含 `close.twig` 时用它渲染，否则返回 `null` 交给调用方回退。
     * 逻辑与 `app\common\util\ThemeRenderer::render()` 同源（active 主题/
     * 模板存在性判断、`realpath()` 纵深防御防路径穿越），但那个方法找不到
     * 模板时回退 JSON，这里需要的是回退 HTML，因此不直接复用、单独写一份
     * 短小的同类逻辑，不改动 `ThemeRenderer`（`theme/`、`admin-ui/` 之外的
     * 后端代码可以改，但本包不需要改一个已经稳定、被多处使用的共享类来
     * 支持一个额外的输出格式分支）。
     *
     * 内置主题的维护页是 `theme/default/close.twig`。独立的 Twig 环境不带主题扩展，
     * 模板须自包含（只用这里传入的变量）。
     */
    private function renderCloseTemplate(string $message): ?string
    {
        $active = (string) $this->configService->get('template')['active'];
        if ($active === '' || !$this->templateListService->exists($active)) {
            return null;
        }

        $realBase = realpath($this->templateListService->basePath());
        if ($realBase === false) {
            return null;
        }

        $relative = $active . DIRECTORY_SEPARATOR . 'close.twig';
        $realFile = realpath($realBase . DIRECTORY_SEPARATOR . $relative);
        if ($realFile === false || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $twig = new Environment(new FilesystemLoader($realBase));

        // ：原生主题 `close.twig` 的固定文案（九语）与页面语言。
        return $twig->render($relative, [
            // 已净化的 HTML（见 closedPageResponse()），模板用 `|raw` 输出
            'close_reason' => $message,
            'texts'        => StatusPageText::texts(),
            'lang'         => $this->app->lang->getLangSet(),
        ]);
    }

    /**
     * 主题没有 `close.twig` 时的内建维护页。`$message` 是已净化的 HTML，原样输出；
     * `<title>` 照旧是关站说明去标签后的纯文本（见 {@see StatusPage::closedHtml()}）。
     */
    private function fallbackHtml(string $message): string
    {
        return StatusPage::closedHtml(
            $message,
            StatusPageService::traceId($this->app->request),
            $this->app->lang->getLangSet(),
            (string) $this->configService->get('site')['name'],
        );
    }
}
