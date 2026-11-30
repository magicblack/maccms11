<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;

/**
 * 防爬虫限频（，v10 `application/common/behavior/AntiScrape.php` + `util/SlidingWindowIpLimiter.php`，
 * 配置 `app.anti_scrape_*` 共 9 键，出厂全部关闭）。
 *
 * v10 把限频分成两个入口：`ENTRANCE=='index'` 的四个 `ajax/*` XHR 动作（`suggest`/`data`/`search_hot`/`search_history`，
 * 每个动作一个计数器 `ix_<动作>`）与 `ENTRANCE=='api'` 的全部请求（计数器 `api_all`，带搜索参数的请求再叠一个
 * `api_search`）。v11 没有 `ajax` 控制器，前台页面用的搜索 XHR 就是原生 `/api/search*`，所以两个入口都落在 API 应用上：
 *
 * - `/api/search`、`/api/search/suggest`、`/api/search/hot`、`/api/search/history` 归「前台 XHR」组，只受 `index_*` 约束
 *   （`ix_data`/`ix_suggest`/`ix_search_hot`/`ix_search_history`），不再叠 `api_*`——两组各管各的，同 v10 入口分离；
 * - 其它 API 应用请求（原生 `/api/*` 与旧入口 `api.php/*`，二者进入 API 应用时 pathinfo 形状相同）受 `api_*` 约束。
 * - v10 旧地址 `index.php/ajax/{suggest,data,search_hot,search_history}` 由 web 应用输出，经
 *   {@see indexAjaxRetryAfter()} 计入同一组 `ix_*` 计数器，超限按 v10 原样输出 429。
 *
 * 计数：同一 (IP, 计数器) 在窗口内的 Valkey 固定窗口 INCR（第一次命中起算 `window` 秒），超过 `max` 即 429，
 * `Retry-After` 取窗口剩余秒数（v10 Redis 路径同款）。v10 在 Redis 不可用时回落到 `runtime/` 文件计数（单机、写本地磁盘），
 * 违反无状态铁律，v11 不保留：Valkey 异常一律 fail-open（放行，同 v10「不因 Redis 抖动拒绝全站」的取向）。
 *
 * 路由串 `controller/action`：pathinfo 去掉 `.html|.htm` 后取前两段小写（缺动作按 `index`），与 v10 `pathControllerAction()` 一致；
 * 豁免名单是 v10 写死的 `timming/index`、`monitor/cron` 加站长配置的 `anti_scrape_api_exempt`（逗号分隔，`\` 当 `/`），
 * 另有 v11 的系统对系统入口（支付网关回调、外部内容接收、验证码/登录背景/robots）硬编码豁免，限频会让它们丢单/失效。
 */
final class AntiScrapeService
{
    /** @var array<string, string> 前台 XHR 组：路由串 => 计数器名后缀（v10 `ix_` + 动作）。 */
    private const INDEX_ROUTES = [
        'search/index'   => 'data',
        'search/suggest' => 'suggest',
        'search/hot'     => 'search_hot',
        'search/history' => 'search_history',
    ];

    /** @var array<int, string> v10 前台 `ajax/<动作>` 旧地址里受 `index_*` 约束的四个动作（`AntiScrape.php:43`），计数器即 `ix_<动作>`。 */
    public const INDEX_AJAX_ACTIONS = ['suggest', 'data', 'search_hot', 'search_history'];

    /** @var array<int, string> v10 写死的豁免路由（监控 cron、定时任务入口）。 */
    private const V10_EXEMPT_ROUTES = ['timming/index', 'monitor/cron'];

    /** @var array<int, string> v11 系统对系统入口精确路径（同 `MaintenanceMode::API_EXEMPT_PATHS`）。 */
    private const SYSTEM_EXEMPT_PATHS = ['captcha', 'admin-login-bg', 'robots'];

    /** @var array<int, string> v11 系统对系统入口路径前缀（支付网关回调、外部内容接收）。 */
    private const SYSTEM_EXEMPT_PREFIXES = ['trade/pay/notify/', 'ingest/'];

    /** @var array<int, string> v10 `apiSearchHeavy()` 判为「搜索型」的参数名，`wd` 另算。 */
    private const SEARCH_PARAMS = [
        'wd', 'vod_name', 'art_name', 'actor_name', 'website_name', 'manga_name', 'topic_name',
        'vod_actor', 'vod_director', 'vod_blurb', 'art_tag', 'vod_tag',
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param array<string, mixed>|\Closure(): array<string, mixed> $params 本次请求的 GET/POST 参数；传闭包时只在需要判定
     *                                                                       「搜索型」时才调用（见 {@see \app\common\middleware\AntiScrape}）
     *
     * @throws ApiException too_many_requests（带 `Retry-After`）
     */
    public function assertAllowed(string $ip, string $pathinfo, array|\Closure $params): void
    {
        $cfg   = $this->configService->get('security');
        $route = self::route($pathinfo);
        if ($route === '') {
            return;
        }

        if (isset(self::INDEX_ROUTES[$route])) {
            if ((bool) $cfg['anti_scrape_index_enabled']) {
                $this->hit($ip, 'ix_' . self::INDEX_ROUTES[$route], (int) $cfg['anti_scrape_index_window_sec'], (int) $cfg['anti_scrape_index_max']);
            }

            return;
        }

        if (!(bool) $cfg['anti_scrape_api_enabled'] || $this->isExempt($route, trim(strtolower($pathinfo), '/'), (string) $cfg['anti_scrape_api_exempt'])) {
            return;
        }

        $this->hit($ip, 'api_all', (int) $cfg['anti_scrape_api_window_sec'], (int) $cfg['anti_scrape_api_max']);

        if (self::isSearchHeavy($params instanceof \Closure ? $params() : $params)) {
            $this->hit($ip, 'api_search', (int) $cfg['anti_scrape_api_search_window_sec'], (int) $cfg['anti_scrape_api_search_max']);
        }
    }

    /**
     * v10 前台 `index.php/ajax/<动作>` 旧地址的限频。web 应用的旧地址输出
     * （`LegacyIndexAjaxService`）在分发前调用：动作是四者之一且 `anti_scrape_index_enabled` 打开时计一次 `ix_<动作>`——与原生
     * `/api/search*` 是同一个计数器，同一 IP 走新旧地址共用一个窗口。超限返回 `Retry-After` 秒数（≥1），否则（含 Valkey 异常）null。
     */
    public function indexAjaxRetryAfter(string $ip, string $action): ?int
    {
        if (!in_array($action, self::INDEX_AJAX_ACTIONS, true)) {
            return null;
        }
        $cfg = $this->configService->get('security');
        if (!(bool) $cfg['anti_scrape_index_enabled']) {
            return null;
        }

        return $this->count($ip, 'ix_' . $action, (int) $cfg['anti_scrape_index_window_sec'], (int) $cfg['anti_scrape_index_max']);
    }

    /** v10 `pathControllerAction()`：去 `.html|.htm`，取前两段小写；一段时动作为 `index`；空串返回空。 */
    public static function route(string $pathinfo): string
    {
        $path = (string) preg_replace('/\.(html|htm)$/i', '', strtolower(trim($pathinfo, '/')));
        if ($path === '') {
            return '';
        }

        $parts = array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return '';
        }

        return $parts[0] . '/' . ($parts[1] ?? 'index');
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function isSearchHeavy(array $params): bool
    {
        foreach (self::SEARCH_PARAMS as $key) {
            $value = $params[$key] ?? '';
            if (is_scalar($value) && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    private function isExempt(string $route, string $path, string $configured): bool
    {
        $exempt = self::V10_EXEMPT_ROUTES;
        foreach (explode(',', $configured) as $one) {
            $one = strtolower(trim(str_replace('\\', '/', $one)));
            if ($one !== '') {
                $exempt[] = $one;
            }
        }
        if (in_array($route, $exempt, true) || in_array($path, self::SYSTEM_EXEMPT_PATHS, true)) {
            return true;
        }

        foreach (self::SYSTEM_EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 一次计数 + 判定，超限抛 too_many_requests。Valkey 不可用时 fail-open（见类文档）。
     */
    private function hit(string $ip, string $counter, int $windowSec, int $max): void
    {
        $retryAfter = $this->count($ip, $counter, $windowSec, $max);
        if ($retryAfter !== null) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $retryAfter]);
        }
    }

    /** 一次计数：超限返回 `Retry-After` 秒数（≥1），未超限或 Valkey 异常返回 null。 */
    private function count(string $ip, string $counter, int $windowSec, int $max): ?int
    {
        $identity = $counter . ':' . $ip;

        try {
            if ($this->rateLimiter->incrementFixedWindow('anti_scrape', $identity, $windowSec) <= $max) {
                return null;
            }

            return max(1, $this->rateLimiter->fixedWindowRetryAfter('anti_scrape', $identity, $windowSec));
        } catch (\Throwable) {
            return null;
        }
    }
}
