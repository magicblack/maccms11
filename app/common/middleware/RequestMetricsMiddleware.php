<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\service\metric\MonitorMetricKeys;
use app\common\service\monitor\AbnormalAccessBucket;
use app\common\service\monitor\AbnormalAccessRules;
use app\common\util\ClientIp;
use app\common\util\Clock;
use app\common\util\RandomPercent;
use app\Request;
use Closure;
use think\App;
use think\Response;

/**
 * 全局请求指标中间件（阶段 17「监控与安全」计划任务包 17B，取舍 3）：
 * 记录「各路由请求数与错误数」，写入 `MetricsService` 的 Valkey 分钟桶，
 * 不使用任何进程内静态变量（FrankenPHP classic 模式下每请求独立进程，
 * 进程内计数在下一个请求到来前就可能被回收，不能作为数据源）。
 *
 * 与 `app\common\util\TraceId` 一样注册为全局中间件（`app/middleware.php`），
 * `$next($request)` 返回的 `Response` 已经是异常处理器渲染完毕的最终响应
 * （同 `TraceId` 类文档「必须注册为最早执行的中间件」一节的论证）——**但这
 * 个论证只覆盖 `$next()` 内部的异常，不覆盖 `$next()` 返回之后本类自己新增
 * 的代码**（独立审核 P0-1 返工指出的论证范围被静默扩大：曾经据此认为下面
 * 两次 `incrementCounter()` 调用不需要 try/catch，实测 Valkey 不可达时会让
 * 一个本来完全不碰 Valkey、能在 25ms 内正确返回 401 的请求变成 500，
 * 监控系统自己变成了第二个故障源）。现在的正确论证是：本类确实不需要包
 * try/catch，但原因是 **`MetricsService::incrementCounter()`/`observeDuration()`
 * 自己保证绝不抛异常**（见该类文档），不是因为"`$next()` 之后的代码天然
 * 安全"——这两件事不能混为一谈，以后再往这个方法里加别的调用时，同样要
 * 先确认那个调用是否有这个保证，不能想当然套用本条注释。
 *
 * **`tag` 的构造**（有界基数，见 `MetricsService` 类文档「`tag` 由调用方
 * 决定但必须是有界基数的值」）：`"{METHOD} /{app}/{归一化后的路径}"`，
 * `{app}` 是 `think\App::http->getName()`（`admin`/`api`/`web`），路径里
 * 每一段纯数字的段落被替换为 `:id`（如 `/admin/audits/123` →
 * `/admin/audits/:id`），本仓库后台路由里的动态段清一色是数字 ID
 * （`route.php` 里的 `:id`/`:mid`/`:rid` 等均 `pattern(['...' => '\d+'])`），
 * 这一条归一化规则覆盖绝大多数场景。`$request->pathinfo()` 本身**不含**
 * 应用名前缀（think-multi-app 在解析多应用时已经从路径里剥掉），必须
 * 在 `$next($request)` 返回之后自己读 `$this->app->http->getName()`
 * 把它拼回去——否则 `admin`/`api` 两个应用里恰好同名的路径会被合并成
 * 同一个 tag，指标就分不清是哪个应用产生的流量。
 * **未匹配到任何路由**（响应状态 404）时一律记成固定 tag
 * `__unmatched__`，不使用原始路径——否则一次路径扫描攻击就能在一分钟内
 * 的哈希桶里制造出海量字段（拒绝服务风险，不是本类需要再做限流的理由，
 * 限流是另一层职责，本类只负责不给攻击者提供一个"越扫描、桶越大"的
 * 放大器）。
 *
 * **错误的定义**：`http_error` 只统计状态码 ≥ 500（服务端错误）——4xx
 * 是校验失败/权限拒绝等预期内的正常业务响应，混进"错误"计数会让告警
 * （17C）在正常运营下持续触发。
 *
 * **限流拒绝单独计一次 `http_rate_limited`**（状态码恰好 429，独立审核
 * P1-4 返工补齐）：`docs/contracts/admin-metrics.md` 早前对 17D 承诺
 * "可以复用既有限流器的拒绝计数"，但全仓库约 20 处 429 拒绝实现
 * （登录失败限流、短信/OpenAPI 配额、SSE 并发上限等，各自独立实现，
 * 没有共同基类）当时其实从未调用过 `incrementCounter()`，这是一句不实
 * 的文档。这里没有逐个去改那 20 处调用点——本类已经是全局中间件，
 * 已经在读每个请求最终的 `$response->getCode()`，`status===429` 时
 * 顺手记一次即可，天然覆盖全部现有与未来任何新增的限流实现，一处改动
 * 生效于所有调用点。429 不计入 `http_error`（只统计 ≥500）也不冲突：
 * 两者回答的是不同问题，`http_error` 是"服务端出错了多少次"，
 * `http_rate_limited` 是"限流拒绝了多少次"，一次 429 响应只应该计一次
 * 限流拒绝，不应该被误算成一次服务端错误。
 *
 * **开关、采样与慢请求**：
 * `monitor.req_metrics_enabled` 关闭时一个指标都不记；`monitor.req_sample_rate`（1–100）小于 100 时按 v10 判定式
 * `roll() > rate` 跳过本次，命中的请求按 `w = intdiv(100, rate)` 放大计数（v10 `intval(100 / $rate)`），使抽样后的总量
 * 仍近似全量；耗时（从 `App::getBeginTime()`，即框架开始处理本请求起算，对应 v10 的 `MAC_START_TIME`）不小于
 * `monitor.slow_ms` 时另记 `http_slow`，同样加权。随机数走可注入的 `RandomPercent`（`AccessLogSampler` 同款，测试可换成
 * 脚本化序列做精确断言）。读开关是 `ConfigService::get('monitor')`（命中 Valkey 缓存；Valkey 不可用时它自己降级查库，
 * 不向上抛）。
 *
 * **v10 监控键**：同一份抽样权重下另记 `http.req`（全局与 `|入口`）、
 * `http.2xx/3xx/4xx/5xx`（≥500 / ≥400 / ≥300 / 其余）、`http.5xx|入口`、`http.lat.sum`（毫秒×权重）、延迟直方图
 * `http.lat.b<i>`（{@see MonitorMetricKeys::latencyBucketIndex()}）与 `http.slow`。入口照 v10 `ENTRANCE`：前台 `index`、
 * 后台 `admin`、接口 `api`（含 `openapi`），其余 `other`。v10 不统计监控 cron 端点自己（`isCronEndpoint()`，`:255-268`），
 * 这些 v10 键同样跳过 `monitor/cron`。
 *
 * **一个请求只碰一次 Valkey**：上面这些与既有的 `http_request`/`http_error`/`http_rate_limited`/`http_slow` 合成一次
 * `MetricsService::recordMany()`（一条 Lua）。原来最多 4 次往返，现在 1 次——Valkey「建连成功但不响应」时请求只多等一次读超时。
 *
 * **按 IP 打点**：`security.anomaly_track_enabled`
 * 开启时，在上面的开关与采样之后、按同一权重给本请求的客户端 IP 计请求数、4xx、5xx、扫描路径、坏 UA、被防爬虫拦截，
 * 并记下最近的 UA 与路径（{@see AbnormalAccessBucket::record()}，一条 Lua）。它与上面的指标是两套键，开启跟踪时请求多一次
 * Valkey 往返（v10 同样多一次 flock 读改写，出厂关闭）；监控 cron 端点同样不计（v10 `record()` 在 `recordIp()` 之前就返回）。
 * `security` 配置复用 `IpAccessGuard` 已读到的那份（`$request->securityConfig`），没经过它的请求才自己读一次；关闭时不触达 Valkey。
 */
final class RequestMetricsMiddleware
{
    private const UNMATCHED_TAG  = '__unmatched__';
    private const MAX_TAG_LENGTH = 200;

    public function __construct(
        private readonly App $app,
        private readonly MetricsService $metricsService,
        private readonly ConfigService $configService,
        private readonly RandomPercent $randomPercent,
        private readonly AbnormalAccessBucket $abnormalAccessBucket,
        private readonly Clock $clock,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $cfg = $this->configService->get('monitor');
        if (!(bool) ($cfg['req_metrics_enabled'] ?? true)) {
            return $response;
        }
        $rate = min(100, max(1, (int) ($cfg['req_sample_rate'] ?? 100)));
        if ($rate < 100 && $this->randomPercent->roll() > $rate) {
            return $response;
        }
        $weight = intdiv(100, $rate);

        $status  = $response->getCode();
        $tag     = $status === 404 ? self::UNMATCHED_TAG : $this->buildTag($request);
        $slowMs  = (int) ($cfg['slow_ms'] ?? 1000);
        $elapsed = max(0, (int) round((microtime(true) - $this->app->getBeginTime()) * 1000));
        $slow    = $slowMs > 0 && $elapsed >= $slowMs;

        $rows = [['c', MetricsService::METRIC_HTTP_REQUEST, $tag, $weight]];
        if ($status >= 500) {
            $rows[] = ['c', MetricsService::METRIC_HTTP_ERROR, $tag, $weight];
        }
        if ($status === 429) {
            $rows[] = ['c', MetricsService::METRIC_HTTP_RATE_LIMITED, $tag, $weight];
        }
        if ($slow) {
            $rows[] = ['c', MetricsService::METRIC_HTTP_SLOW, $tag, $weight];
        }
        if (!$this->isCronEndpoint($request)) {
            $class    = MonitorMetricKeys::statusClass($status);
            $entrance = $this->entrance();
            array_push(
                $rows,
                ['c', 'http.req', '', $weight],
                ['c', 'http.req', $entrance, $weight],
                ['c', 'http.' . $class, '', $weight],
                ['c', 'http.lat.sum', '', $elapsed * $weight],
                ['c', MonitorMetricKeys::latencyBucketKey(MonitorMetricKeys::latencyBucketIndex($elapsed)), '', $weight],
            );
            if ($class === '5xx') {
                $rows[] = ['c', 'http.5xx', $entrance, $weight];
            }
            if ($slow) {
                $rows[] = ['c', 'http.slow', '', $weight];
            }
        }
        $this->metricsService->recordMany($rows);
        if (!$this->isCronEndpoint($request)) {
            $this->recordIp($request, $status, $weight);
        }

        return $response;
    }

    /**
     * v10 `MonitorRequest::recordIp()`（:164-193）。路径照 v10 `strtolower($req->pathinfo())`：站点内完整路径、去掉前导 `/`。
     */
    private function recordIp(Request $request, int $status, int $weight): void
    {
        $security = $request->securityConfig ?? $this->configService->get('security');
        if (($security['anomaly_track_enabled'] ?? false) !== true) {
            return;
        }

        $ua    = $request->header('user-agent', '');
        $ua    = is_string($ua) ? $ua : '';
        $path  = strtolower(ltrim(rawurldecode((string) parse_url($request->url(), PHP_URL_PATH)), '/'));
        $delta = ['h' => $weight];
        if ($status >= 400 && $status < 500) {
            $delta['e4'] = $weight;
        } elseif ($status >= 500) {
            $delta['e5'] = $weight;
        }
        if (AbnormalAccessRules::isScanPath($path)) {
            $delta['scan'] = $weight;
        }
        if (AbnormalAccessRules::isBadUa($ua)) {
            $delta['bad_ua'] = $weight;
        }
        if ($request->antiScrapeBlocked) {
            $delta['blk'] = $weight;
        }

        $this->abnormalAccessBucket->record((int) $this->clock->now(), ClientIp::resolve($request), $delta, $ua, $path, (int) ($security['anomaly_track_max_ip'] ?? 300));
    }

    /** v10 `ENTRANCE`（`index.php`/`admin.php`/`api.php` 各自定义）。 */
    private function entrance(): string
    {
        return match ((string) $this->app->http->getName()) {
            'web'            => 'index',
            'admin'          => 'admin',
            'api', 'openapi' => 'api',
            default          => 'other',
        };
    }

    /** v10 `MonitorRequest::isCronEndpoint()`：监控 cron 端点自己不计入，否则监控会自我污染。 */
    private function isCronEndpoint(Request $request): bool
    {
        return str_contains(strtolower((string) $request->pathinfo()), 'monitor/cron');
    }

    private function buildTag(Request $request): string
    {
        $appName = (string) $this->app->http->getName();
        $path    = '/' . ltrim((string) $request->pathinfo(), '/');
        // 防御性单行：只归一化纯数字段，不归一化整段路径——否则
        // `/admin/collect` 这类本身就带数字或字母混合的资源名也会被
        // 误伤成 `:id`。
        $normalized = preg_replace('#/\d+(?=/|$)#', '/:id', $path);
        $normalized = $normalized ?? $path;

        $fullPath = $appName !== '' ? '/' . $appName . $normalized : $normalized;
        $tag      = strtoupper($request->method()) . ' ' . $fullPath;

        return mb_substr($tag, 0, self::MAX_TAG_LENGTH);
    }
}
