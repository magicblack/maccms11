<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\service\analytics\AnalyticsIngestService;
use app\common\service\analytics\AnalyticsVisitor;
use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\util\AnalyticsUa;
use app\common\util\ClientIp;
use app\common\util\DeviceCategoryClassifier;
use app\common\util\SessionIdGenerator;
use app\Request;
use Closure;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 服务端浏览采集：开关打开时，
 * 前台页面（GET、200、HTML）渲染完成后写一条 pageview，页面缓存命中同样记录（v10 挂在缓存短路之前）。
 * 路由 = 路径 + 查询串（v10 `request()->url()`）。会话 id 放在 Cookie `mac_ana_sid`（非 HttpOnly，前端统计脚本可复用它上报，
 * 由 `AnalyticsIngestService` 去重）；30 分钟滑动过期，同 v10 `SESSION_IDLE_SEC`。
 * 采集失败只记日志，绝不影响页面（v10 同）。
 *
 * （v10 `AnalyticsServerTracker::track()` 的其余字段）：
 * - 访客：Cookie `mac_ana_vid`（v10 同名），没有就种一个（`v_` + 16 位，10 年，非 HttpOnly，beacon 要读）；
 * - 会员：页面登录态（`UserAuthService::resolvePageUser()`，与会员页同一套 token 校验），游客 0；
 * - 内容与分类：`ThemeRenderer` 写进 `Request::$analyticsContent` 的维度（页面缓存命中时由 `PageCacheGate` 恢复）；
 * - 来源域名取 Referer 头，渠道取查询参数 `utm_source`，没有再取 `channel`（v10 `input('get.utm_source', input('get.channel'))`）；
 * - ：只记 v10 `label_fetch()` 那类页面（`Request::$analyticsPage === true`，由 `ThemeRenderer` 标记，会员中心等为 false，
 *   不经 `ThemeRenderer` 的 HTML 为 null）；非片段的脚本请求（`HX-Request`/`X-Requested-With`/`Sec-Fetch-Dest: empty`）也不记——
 *   v11 默认主题把整页当数据源拉取，不是访客看了那一页。片段接口（`ajaxTemplate` 非空）照 v10 记（`Vod::ajax_show()` 走 `label_fetch()`）。
 * - 在最后一个 `</body>` 前注入 `window.MAC_ANA_SS=1` 与 `/static_new/js/analytics_beacon.js`（v10 `All::analytics_inject()`），
 *   beacon 只在离开页时上报停留（`page_leave`），不再报浏览。注入在页面缓存之后做，缓存里的正文不含它，每次响应各自注入。
 *
 * 只记真人浏览（页面照常返回，只是不采集）：
 * - 自动化客户端（{@see DeviceCategoryClassifier::isAutomated()}：自报的爬虫、curl / HTTP 库 / 无头浏览器、空 UA）不记、
 *   不种 Cookie、不注入 beacon。空 UA 与 v10 不同（v10 照记），真实浏览器一定带 UA。蜘蛛计数由排在后面的
 *   `SpiderStatTrack` 负责，不受影响。
 * - 没有访客 Cookie 的请求先不记：种访客、会话 Cookie 与待确认浏览 Cookie（{@see AnalyticsIngestService::pendingServerPv()}），
 *   注入 `MAC_ANA_SS=0` 的 beacon。页面脚本随即 `POST /api/pv` 或下一次页面请求带回 Cookie 时才确认记下；
 *   每次都不带 Cookie 的客户端一条都不记，不再每个请求算一个新访客。
 */
final class ServerPageviewTrack
{
    public const COOKIE = 'mac_ana_sid';

    private const SESSION_IDLE_SEC = 1800;

    /** v10 `cookie(self::VISITOR_COOKIE, $vid, 3650 * 86400)`。 */
    private const VISITOR_COOKIE_SEC = 3650 * 86400;

    public const BEACON_SRC = '/static_new/js/analytics_beacon.js';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AnalyticsIngestService $analyticsService,
        private readonly UserAuthService $userAuthService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (!$request->isGet() || $response->getCode() !== 200 || !str_contains(strtolower((string) $response->getHeader('Content-Type')), 'text/html')) {
            return $response;
        }
        if ($request->analyticsPage !== true || ($request->ajaxTemplate === null && self::isScriptFetch($request))) {
            return $response;
        }
        $userAgent = $request->header('user-agent');
        $userAgent = is_string($userAgent) ? $userAgent : '';
        if (DeviceCategoryClassifier::isAutomated($userAgent)) {
            return $response;
        }

        try {
            if (!(bool) $this->configService->get('analytics')['server_track']) {
                return $response;
            }

            $cookie  = $request->cookie(self::COOKIE);
            $referer = $request->header('referer');
            $content = $request->analyticsContent ?? ['content_ref' => '', 'type_id' => 0];
            $page    = $content + [
                'referer_host' => AnalyticsUa::refererHost(is_string($referer) ? $referer : ''),
                'request_host' => AnalyticsIngestService::requestHost($request),
            ];
            $channel   = self::channel($request);
            $visitorId = AnalyticsVisitor::normalize($request->cookie(AnalyticsVisitor::COOKIE));

            if ($visitorId === '') {
                $sessionId = SessionIdGenerator::generate();
                $response->cookie(AnalyticsVisitor::COOKIE, AnalyticsVisitor::generate(), ['expire' => self::VISITOR_COOKIE_SEC, 'path' => '/', 'httponly' => false, 'samesite' => 'Lax']);
                $pendingValue = AnalyticsIngestService::pendingServerPv($sessionId, $request->url(), $page, $channel === '' ? null : $channel);
                if ($pendingValue !== '') {
                    $response->cookie(AnalyticsIngestService::PENDING_COOKIE, $pendingValue, ['expire' => AnalyticsIngestService::PENDING_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
                }
                $response->cookie(self::COOKIE, $sessionId, ['expire' => self::SESSION_IDLE_SEC, 'path' => '/', 'httponly' => false, 'samesite' => 'Lax']);
                self::injectBeacon($response, false);

                return $response;
            }

            $ip      = ClientIp::resolve($request);
            $visitor = new AnalyticsVisitor($visitorId, (int) ($this->userAuthService->resolvePageUser($request)->id ?? 0));
            $pending = $request->cookie(AnalyticsIngestService::PENDING_COOKIE);
            if (is_string($pending) && $pending !== '') {
                $this->analyticsService->confirmPendingServerPv($pending, $ip, $userAgent, $visitor, is_string($cookie) && $cookie !== '' ? $cookie : null);
                $response->cookie(AnalyticsIngestService::PENDING_COOKIE, '', ['expire' => -3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
            }

            $sessionId = $this->analyticsService->recordServerPv(
                $ip,
                $userAgent,
                is_string($cookie) ? $cookie : null,
                $request->url(),
                $visitor,
                $page,
                $channel === '' ? null : $channel,
            );

            $response->cookie(self::COOKIE, $sessionId, ['expire' => self::SESSION_IDLE_SEC, 'path' => '/', 'httponly' => false, 'samesite' => 'Lax']);
            self::injectBeacon($response, true);
        } catch (Throwable $e) {
            Log::record('服务端浏览采集失败（不影响页面）：' . $e->getMessage(), 'warning');
        }

        return $response;
    }

    /** 浏览器脚本发起的请求（htmx、jQuery/手写 XHR，HTTPS 站点上的 `fetch()`）。 */
    private static function isScriptFetch(Request $request): bool
    {
        $header = static function (string $name) use ($request): string {
            $value = $request->header($name);

            return is_string($value) ? strtolower(trim($value)) : '';
        };

        return $header('hx-request')       === 'true'
            || $header('x-requested-with') === 'xmlhttprequest'
            || $header('sec-fetch-dest')   === 'empty';
    }

    /** v10 `input('get.utm_source', input('get.channel', ''))`，截到 64。 */
    private static function channel(Request $request): string
    {
        foreach (['utm_source', 'channel'] as $key) {
            $value = $request->get($key);
            if (is_string($value) && trim($value) !== '') {
                return mb_substr(trim($value), 0, 64);
            }
        }

        return '';
    }

    /**
     * v10 `All::analytics_inject()`：`</body>` 前插入开关位与 beacon（只换最后一个 `</body>`，正文里别处出现的同名字面量不动）。
     * `$serverRecorded` 为 false（首访待确认）时开关位为 0，beacon 随即 `POST /api/pv` 确认这次浏览。
     */
    private static function injectBeacon(Response $response, bool $serverRecorded): void
    {
        $html = (string) $response->getContent();
        $pos  = strripos($html, '</body>');
        if ($pos === false) {
            return;
        }
        $tag = '<script>window.MAC_ANA_SS=' . ($serverRecorded ? '1' : '0') . ';</script>' . "\n" . '<script src="' . self::BEACON_SRC . '" defer></script>' . "\n";
        $response->content(substr($html, 0, $pos) . $tag . substr($html, $pos));
    }
}
