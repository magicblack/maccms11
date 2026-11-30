<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\IpRegionService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\AnalyticsUa;
use app\common\util\ClientIp;
use app\common\util\DeviceCategoryClassifier;
use app\common\util\DomainNormalizer;
use app\common\util\IpTruncator;
use app\common\util\SessionIdGenerator;
use app\Request;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 埋点上报编排（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * `POST /api/pv`/`POST /api/events` 的全部业务规则都在本类，Controller
 * 只做形状校验 → 调用本类 → 出参（规范新铁律 2）。
 *
 * **取舍 5 落地**：本类只做「白名单/上限校验 + 限频」，真正的 `INSERT`
 * 全部经 `StatSessionLogger`/`StatPvLogger`/`StatEventLogger` 写入 Valkey
 * 缓冲，落库走既有 `BufferFlushService`，不在请求内 `INSERT`。
 *
 * **取舍 8 落地**：
 * - session id 由 `SessionIdGenerator::generate()` 生成（随机值，不接受
 *   任何调用方传入的种子，本类也从未把 uid/任何用户标识传给它）；前台
 *   已持有 `session_id` 时原样复用（格式已经过 `AnalyticsPvValidate`/
 *   `AnalyticsEventsValidate` 的正则校验）。
 * - IP 落库前经 `IpTruncator::truncate()` 截断，本类从不把
 *   `ClientIp::resolve()` 解析出的原始 IP 传给任何 Logger。
 * - User-Agent 落库前经 `DeviceCategoryClassifier::classify()` 归一化，
 *   本类从不把原始 User-Agent 字符串传给任何 Logger。
 * - **地区**：仅当
 *   `config.analytics.track_region` 打开时，才用原始 IP 查一次本地 IP 归属库，
 *   把**省份简码**（如 `GD`）传给 `StatSessionLogger`；原始 IP 查完即丢，
 *   不落库、不传给任何 Logger。关闭时一行解析都不执行，缓冲内容与改动前逐字节相同。
 *   解析口径照 v10 `AnalyticsRegion::resolve()`：非法 IP、内网/保留段 → 空串；
 *   库异常 → 空串（只记 warning，埋点失败不能影响上报本身）。
 *
 * **限频**：复用 `SocialRateLimiter`，
 * 先按来源 IP 的限流聚合桶（`ClientIp::rateLimitBucket()`，IPv6 /64 聚合）消费
 * `rate_limit_ip`，请求带了 `session_id` 再按访客消费 `rate_limit_visitor`。换发新
 * `session_id` 绕不过 IP 维度。`POST /api/pv` 域 `analytics_pv`/`analytics_pv_visitor`，
 * `POST /api/events` 域 `analytics_events`/`analytics_events_visitor`，两个端点配额互不影响。
 *
 * **事件名/属性键白名单**：`config.analytics.events`/`event_prop_keys`
 * （派单原文：「开放任意键等于让前端把任意脏数据写进库，且后续聚合无法
 * 建索引」）。任一事件命中白名单之外、或任一属性键不在白名单内，整批
 * 请求一律 422 `validation_failed`（拒绝式：批内任何一条不合法都拒绝整批，
 * 不做"跳过坏的、只落好的"这种部分成功语义——部分成功会让客户端难以判断
 * 具体是哪一条失败，且掩盖了前端埋点配置错误）。** 起白名单是可选项**
 * （`config.analytics.events_whitelist`，出厂关 = v10）：关闭时事件名照 v10
 * `Analytics::isAllowedEventCode()` 按正则判定、属性键不过滤（字节上限照旧）。
 *
 * **v10 采集字段**：访客 `visitor_id`、会员 `user_id`（{@see AnalyticsVisitor}，由入口解析）、
 * UA 解析的 `device_type`/`os`/`browser`（{@see AnalyticsUa}，照 v10）随缓冲 member 的扩展段写入；浏览另带
 * `type_id`/`referer_host`/`prev_path`，事件另带 `mid`/`rid`/离开页的 `path`。会话的落地/离开路径、浏览数、时长、
 * 跳出，浏览的上一页与停留时长都在落库时由 flusher 算（见各 flusher 类文档），请求内不多读一次 Valkey。
 *
 * **爬虫不记浏览**：UA 自报爬虫身份（{@see DeviceCategoryClassifier::classify()} 为 `bot`）的请求，所有浏览写入路径
 * （`POST /api/pv`、v10 `api.php/analytics/pageview`、服务端浏览采集及其待确认浏览）一律不写 `stat_pv`，也不写会话；
 * 接口照常返回成功，不向爬虫暴露判定。这里只认自报的爬虫，不认 curl / HTTP 库 / 空 UA——v10 接口的调用方包括
 * 原生 App（okhttp 等 UA 是真人）；页面请求的更严判定在 `ServerPageviewTrack`（{@see DeviceCategoryClassifier::isAutomated()}）。
 */
final class AnalyticsIngestService
{
    /** 服务端已记 pageview 的标记存活秒数（前端统计脚本在页面加载后立即上报，5 分钟足够）。 */
    private const SERVER_MARK_TTL = 300;

    /**
     * 待确认浏览 Cookie（见 {@see pendingServerPv()}）。HttpOnly：只在服务端读写，统计脚本不需要它。
     */
    public const PENDING_COOKIE = 'mac_ana_pend';

    /** 待确认浏览的有效期：与会话 Cookie 的 30 分钟滑动过期一致。 */
    public const PENDING_TTL = 1800;

    /** v10 `Analytics::isAllowedEventCode()`（对小写后的事件码判定）。 */
    public const EVENT_CODE_PATTERN = '/^[a-z0-9_:\-\.]{1,48}$/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly StatSessionLogger $sessionLogger,
        private readonly StatPvLogger $pvLogger,
        private readonly StatEventLogger $eventLogger,
        private readonly IpRegionService $ipRegionService,
    ) {
    }

    /**
     * `POST /api/pv`。
     *
     * @param array<string, mixed> $data 已经过 `AnalyticsPvValidate` 的请求体；v10 兼容接口另可带 `type_id`/`prev_path`/`referer_host`
     *
     * 带了待确认浏览 Cookie（`$pendingCookie`，首访页面注入的统计脚本随即上报）且会话一致时，改为确认那条服务端浏览
     * （{@see confirmPendingServerPv()}，带齐分类、来源域名、渠道），本次请求不另记一条，也不扣限频配额——待确认浏览
     * 只能由页面渲染产生、每个会话只确认一次，限频挡不住的量页面请求本身就能产生。
     *
     * @return array{session_id: string}
     *
     * @throws ApiException too_many_requests
     */
    public function recordPv(string $ip, string $userAgent, array $data, ?AnalyticsVisitor $visitor = null, ?string $pendingCookie = null, ?Request $request = null): array
    {
        if (self::isBot($userAgent)) {
            return ['session_id' => $this->resolveSessionId($data['session_id'] ?? null)];
        }

        $cfg = $this->configService->get('analytics');

        $claimed = is_string($data['session_id'] ?? null) ? $data['session_id'] : null;
        if ($claimed !== null && $this->confirmPendingServerPv($pendingCookie, $ip, $userAgent, $visitor ?? new AnalyticsVisitor(), $claimed)) {
            return ['session_id' => $claimed];
        }

        $this->guardRate('pv', $ip, $data, $cfg);

        // ：服务端渲染时已记过同一会话同一路由（见 {@see recordServerPv()}），前端再报一次不重复计数；一个标记只抵消一次。
        if ((bool) $cfg['server_track'] && is_string($data['session_id'] ?? null) && $this->consumeServerMark($data['session_id'], (string) $data['route'])) {
            return ['session_id' => $data['session_id']];
        }

        $data['request_host'] = self::requestHost($request);

        return ['session_id' => $this->writePv($ip, $userAgent, $data, $cfg, $visitor ?? new AnalyticsVisitor())];
    }

    /**
     * `POST /api/heartbeat`：前台 beacon 在访客在场（页面可见、窗口有焦点、5 分钟内有操作或正在播放媒体、联网、未冻结）时每 2 分钟上报一次，
     * 让停在同一页的访客继续落在「当前在线」（`MonitorBizSampler`：`stat_pv` 近 300 秒去重访客）的窗口里。
     *
     * 照作者要求（2026-11-08）**写一条普通 `stat_pv`**（与 {@see recordPv()} 同一条缓冲写入路径，并同样续会话），所以心跳行
     * 与真实浏览在明细表里不可区分：会计入 PV、使会话不再算跳出、生成同路由的「上一页」、截短上一条浏览的停留时长。
     * 与 `recordPv()` 的区别：限频域独立（`analytics_heartbeat`/`analytics_heartbeat_visitor`，与 pv 各自计数）；不消费服务端
     * 浏览采集的去重标记（心跳不是重复上报的那次浏览）；UA 自报爬虫的请求不写（照常返回 `session_id`，不暴露判定）。
     *
     * @param array<string, mixed> $data 已经过 `AnalyticsPvValidate` 的请求体（只含 `session_id`、`route`）
     *
     * @return array{session_id: string}
     *
     * @throws ApiException too_many_requests
     */
    public function recordHeartbeat(string $ip, string $userAgent, array $data, ?AnalyticsVisitor $visitor = null, ?Request $request = null): array
    {
        if (self::isBot($userAgent)) {
            return ['session_id' => $this->resolveSessionId($data['session_id'] ?? null)];
        }

        $cfg = $this->configService->get('analytics');

        $this->guardRate('heartbeat', $ip, $data, $cfg);
        $data['request_host'] = self::requestHost($request);

        return ['session_id' => $this->writePv($ip, $userAgent, $data, $cfg, $visitor ?? new AnalyticsVisitor())];
    }

    /** 只消费域名中间件的解析结果，未执行解析时不得回退原始请求头。 */
    public static function requestHost(?Request $request): string
    {
        $context = $request?->domainContext;
        $domain  = is_array($context) ? ($context['domain'] ?? null) : null;

        return is_string($domain) ? $domain : '';
    }

    /**
     * 续会话并写一条浏览（缓冲写入，见 `StatSessionLogger`/`StatPvLogger`）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $cfg  `config.analytics`
     *
     * @return string 本次使用的会话 id
     */
    private function writePv(string $ip, string $userAgent, array $data, array $cfg, AnalyticsVisitor $visitor): string
    {
        $sessionId      = $this->resolveSessionId($data['session_id'] ?? null);
        $deviceCategory = DeviceCategoryClassifier::classify($userAgent);
        $ipTruncated    = IpTruncator::truncate($ip);
        $regionCode     = $this->resolveRegionCode($ip, $cfg);
        $source         = isset($data['source']) ? (string) $data['source'] : null;
        $contentRef     = isset($data['content_ref']) ? (string) $data['content_ref'] : '';
        $route          = mb_substr((string) $data['route'], 0, 255);

        $this->sessionLogger->touch($sessionId, $source, $deviceCategory, $ipTruncated, $regionCode, self::sessionExt($userAgent, $visitor, $route));
        $this->pvLogger->log($sessionId, $route, $contentRef, self::pvExt($visitor, $data));

        return $sessionId;
    }

    /**
     * 服务端浏览采集：页面渲染时由
     * `app\web\middleware\ServerPageviewTrack` 调用，写会话与 pageview（同 {@see recordPv()} 的缓冲写入；不限频，v10 服务端埋点同样不限）。
     * 记完在 Valkey 留一个「已记」标记，前端统计脚本随后用同一会话、同一路由上报 `POST /api/pv` 时据此跳过（{@see consumeServerMark()}）。
     * 调用方负责判断开关与吞掉异常。
     *
     * ：`$page` 带页面的 `content_ref`/`type_id`（`ThemeRenderer` 按逻辑页面算出，见 `app\Request::$analyticsContent`）与
     * `referer_host`，`$source` 为 v10 `channel`（`utm_source`/`channel` 查询参数）。
     *
     * @param array{content_ref?: string, type_id?: int, referer_host?: string, request_host?: string} $page
     *
     * @return string 本次使用的会话 id（`$sessionId` 不合法时新发一个）
     */
    public function recordServerPv(string $ip, string $userAgent, ?string $sessionId, string $route, ?AnalyticsVisitor $visitor = null, array $page = [], ?string $source = null): string
    {
        $sessionId = $sessionId !== null && SessionIdGenerator::isValid($sessionId) ? $sessionId : SessionIdGenerator::generate();
        $route     = mb_substr($route, 0, 255);

        $this->writeServerPv($ip, $userAgent, $sessionId, $route, $visitor ?? new AnalyticsVisitor(), $page, $source);

        try {
            Cache::store('redis')->set(self::serverMarkKey($sessionId, $route), 1, self::SERVER_MARK_TTL);
        } catch (Throwable $e) {
            Log::record('服务端浏览采集去重标记写入失败（前端再报会多记一次）：' . $e->getMessage(), 'warning');
        }

        return $sessionId;
    }

    /**
     * 没有访客 Cookie 的首访：先不记，把这次浏览的维度编码进待确认 Cookie（值由调用方以 {@see PENDING_COOKIE} 下发）。
     * 之后同一浏览器带着 Cookie 回来——页面里的统计脚本上报 `POST /api/pv`（{@see recordPv()}），或者下一次页面请求
     * （`ServerPageviewTrack`）——才由 {@see confirmPendingServerPv()} 记下。不保留 Cookie、不执行脚本的客户端（curl、
     * HTTP 库、每次都新开的爬虫）因此一条都不记，而真人首访照常计入，落地页的分类、来源域名、渠道一个不丢。
     *
     * 签名：值是 `base64url(json).base64url(hmac)`。分类、来源域名、渠道不在 `/api/pv` 请求体里，确认又发生在限频之前，
     * 不签名的话客户端可以自己拼一条并跳过配额。密钥取数据库口令的单向摘要，不新增配置键；口令为空则不下发。读回时先验签，
     * 再逐项校验类型与长度。会员 id、访客 id 不放进 Cookie。不写 Valkey：不回来的客户端在服务端不留任何东西。
     *
     * @param array{content_ref?: string, type_id?: int, referer_host?: string, request_host?: string} $page
     */
    public static function pendingServerPv(string $sessionId, string $route, array $page = [], ?string $source = null): string
    {
        $payload = [
            's' => $sessionId,
            'r' => mb_substr($route, 0, 255),
            'c' => (string) ($page['content_ref'] ?? ''),
            't' => (int) ($page['type_id'] ?? 0),
            'h' => (string) ($page['referer_host'] ?? ''),
            'd' => (string) ($page['request_host'] ?? ''),
            'o' => $source ?? '',
        ];

        $body = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $sig  = self::pendingSignature($body);

        return $sig === '' ? '' : $body . '.' . $sig;
    }

    /**
     * 确认 {@see pendingServerPv()} 留下的浏览：Cookie 合法（且 `$expectSessionId` 给出时会话一致）就返回 true，表示这个
     * Cookie 已处理、调用方不要再按普通浏览另记；同一会话只写一次（Valkey `SET NX`，存活 {@see PENDING_TTL}），重复确认
     * 返回 true 但不写。Valkey 故障时照写（宁可多记一次，不丢真人首访，同 {@see consumeServerMark()} 的取向）。
     */
    public function confirmPendingServerPv(?string $cookie, string $ip, string $userAgent, AnalyticsVisitor $visitor, ?string $expectSessionId = null): bool
    {
        $pending = self::decodePendingServerPv($cookie);
        if ($pending === null || ($expectSessionId !== null && !hash_equals($pending['s'], $expectSessionId))) {
            return false;
        }

        try {
            $store = Cache::store('redis');
            $key   = $store->getCacheKey('analytics:pend:' . $pending['s']);
            $first = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->set($key, 1, ['nx', 'ex' => self::PENDING_TTL]));
            if ($first === false) {
                return true;
            }
        } catch (Throwable $e) {
            Log::record('待确认浏览去重标记写入失败（按首次确认处理）：' . $e->getMessage(), 'warning');
        }

        $page = ['content_ref' => $pending['c'], 'type_id' => $pending['t'], 'referer_host' => $pending['h'], 'request_host' => $pending['d']];
        $this->writeServerPv($ip, $userAgent, $pending['s'], $pending['r'], $visitor, $page, $pending['o'] === '' ? null : $pending['o']);

        return true;
    }

    /**
     * 待确认浏览的 HMAC。密钥是数据库口令的摘要：口令轮换后未确认的 Cookie 失效，确认失败就走原来的限频写入。
     * 口令为空时返回空串，调用方不下发、也不接受。
     */
    private static function pendingSignature(string $body): string
    {
        $password = app()->config->get('database.connections.mysql.password');
        if (!is_string($password) || $password === '') {
            return '';
        }
        $raw = hash_hmac('sha256', $body, hash('sha256', 'analytics-pending|' . $password, true), true);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @return array{s: string, r: string, c: string, t: int, h: string, d: string, o: string}|null
     */
    private static function decodePendingServerPv(?string $cookie): ?array
    {
        // 新增域名后，合法的多字节路由/渠道加两个长域名可能超过旧的 2048 字节。
        // 保留输入上限，最大 4096 字节，不因攻击者提交超长 Cookie 解码/验签。
        if ($cookie === null || $cookie === '' || strlen($cookie) > 4096) {
            return null;
        }
        $dot = strpos($cookie, '.');
        if ($dot === false || strrpos($cookie, '.') !== $dot) {
            return null;
        }
        $body = substr($cookie, 0, $dot);
        $sig  = substr($cookie, $dot + 1);
        if ($body === '' || $sig === ''
                         || preg_match('/^[A-Za-z0-9_-]+$/', $body) !== 1
                         || preg_match('/^[A-Za-z0-9_-]+$/', $sig)  !== 1) {
            return null;
        }
        $expected = self::pendingSignature($body);
        if ($expected === '' || !hash_equals($expected, $sig)) {
            return null;
        }
        $json = base64_decode(strtr($body, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return null;
        }
        $s = $data['s'] ?? null;
        $r = $data['r'] ?? null;
        $c = $data['c'] ?? null;
        $t = $data['t'] ?? null;
        $h = $data['h'] ?? null;
        // 旧版签名 Cookie 没有域名字段，仍可确认，域名记空。
        $d = $data['d'] ?? '';
        $o = $data['o'] ?? null;
        if (!is_string($s) || !SessionIdGenerator::isValid($s)
                           || !is_string($r) || $r === '' || $r[0] !== '/' || mb_strlen($r) > 255
                           || !is_string($c) || mb_strlen($c)                               > 100
                           || !is_int($t) || $t < 0
                           || !is_string($h) || ($h !== '' && AnalyticsUa::refererHost('http://' . $h) !== $h)
                           || !is_string($d) || ($d !== '' && DomainNormalizer::normalize($d) !== $d)
                           || !is_string($o) || mb_strlen($o) > 64) {
            return null;
        }

        return ['s' => $s, 'r' => $r, 'c' => $c, 't' => $t, 'h' => $h, 'd' => $d, 'o' => $o];
    }

    /**
     * 写一条服务端浏览（会话触达 + pageview），不留「已记」标记。
     *
     * @param array{content_ref?: string, type_id?: int, referer_host?: string, request_host?: string} $page
     */
    private function writeServerPv(string $ip, string $userAgent, string $sessionId, string $route, AnalyticsVisitor $visitor, array $page, ?string $source): void
    {
        if (self::isBot($userAgent)) {
            return;
        }
        $cfg = $this->configService->get('analytics');

        $this->sessionLogger->touch($sessionId, $source, DeviceCategoryClassifier::classify($userAgent), IpTruncator::truncate($ip), $this->resolveRegionCode($ip, $cfg), self::sessionExt($userAgent, $visitor, $route));
        $this->pvLogger->log($sessionId, $route, (string) ($page['content_ref'] ?? ''), self::pvExt($visitor, $page));
    }

    /** UA 自报爬虫身份（见类文档「爬虫不记浏览」）。 */
    private static function isBot(string $userAgent): bool
    {
        return DeviceCategoryClassifier::classify($userAgent) === DeviceCategoryClassifier::BOT;
    }

    /** 原子删除「服务端已记」标记，删到了返回 true。Valkey 故障时按未标记处理（宁可多记一次，不丢前端上报）。 */
    private function consumeServerMark(string $sessionId, string $route): bool
    {
        try {
            $store = Cache::store('redis');
            $key   = $store->getCacheKey(self::serverMarkKey($sessionId, mb_substr($route, 0, 255)));

            return (int) RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->del($key)) === 1;
        } catch (Throwable $e) {
            Log::record('服务端浏览采集去重标记读取失败（按未标记处理）：' . $e->getMessage(), 'warning');

            return false;
        }
    }

    private static function serverMarkKey(string $sessionId, string $route): string
    {
        return 'analytics:ss:' . $sessionId . ':' . md5($route);
    }

    /**
     * `POST /api/events`（批量上报）。
     *
     * @param array<string, mixed> $data 已经过 `AnalyticsEventsValidate` 的请求体
     *
     * @return array{session_id: string, accepted: int}
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function recordEvents(string $ip, string $userAgent, array $data, ?AnalyticsVisitor $visitor = null): array
    {
        $cfg = $this->configService->get('analytics');

        // 一次请求扣 1 次配额，不按条数（v10 一次请求一个事件；批量条数由 `batch_max_items` 管）。
        $this->guardRate('events', $ip, $data, $cfg);

        /** @var mixed $events */
        $events = $data['events'] ?? null;
        if (!is_array($events) || $events === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (count($events) > (int) $cfg['batch_max_items']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $batchJson = json_encode(array_values($events), JSON_THROW_ON_ERROR);
        if (strlen($batchJson) > (int) $cfg['batch_max_bytes']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $maxPropBytes = (int) $cfg['event_props_max_bytes'];

        /** @var array<int, array{name: string, properties_json: string, properties: array<mixed>}> $normalized */
        $normalized = [];

        foreach ($events as $event) {
            $normalized[] = $this->validateAndEncodeEvent($event, $cfg, $maxPropBytes);
        }

        $sessionId      = $this->resolveSessionId($data['session_id'] ?? null);
        $deviceCategory = DeviceCategoryClassifier::classify($userAgent);
        $ipTruncated    = IpTruncator::truncate($ip);
        $regionCode     = $this->resolveRegionCode($ip, $cfg);
        $visitor ??= new AnalyticsVisitor();

        // 事件上报不携带"来源"概念（只有 PV 的首次触达才记录 first_source），
        // 见迁移 `20260920000501_create_stat_session_table.php`。
        $this->sessionLogger->touch($sessionId, null, $deviceCategory, $ipTruncated, $regionCode, self::sessionExt($userAgent, $visitor, ''));

        foreach ($normalized as $item) {
            $props = $item['properties'];
            $this->eventLogger->log($sessionId, $item['name'], $item['properties_json'], self::eventExt($visitor, $userAgent, $regionCode, $props['mid'] ?? null, $props['rid'] ?? null, $props['path'] ?? null));
        }

        return ['session_id' => $sessionId, 'accepted' => count($normalized)];
    }

    /**
     * v10 `api.php/analytics/session`（`application/api/controller/Analytics.php:37-92`，）只建立/刷新会话、不记 PV：
     * 与 {@see self::recordPv()} 同一条写入路径（限频 → `StatSessionLogger::touch()`），限频域为 `analytics_session`
     * （v10 键里的 `action`，与 pv/events 各自计数）。`$sessionId` 由兼容层从 v10 `session_key` 换算，格式已合法。
     *
     * @throws ApiException too_many_requests
     */
    public function touchLegacySession(string $ip, string $userAgent, string $sessionId, ?string $source, ?AnalyticsVisitor $visitor = null, string $appVersion = ''): void
    {
        $cfg = $this->configService->get('analytics');

        $this->guardRate('session', $ip, ['session_id' => $sessionId], $cfg);

        $this->sessionLogger->touch($sessionId, $source, DeviceCategoryClassifier::classify($userAgent), IpTruncator::truncate($ip), $this->resolveRegionCode($ip, $cfg), self::sessionExt($userAgent, $visitor ?? new AnalyticsVisitor(), '', $appVersion));
    }

    /**
     * v10 `api.php/analytics/event`（`Analytics.php:157-214`，）：一次一个事件。与 {@see self::recordEvents()} 同一条
     * 写入路径与同一套限频（域 `analytics_events`），事件名同样只收 `analytics.events` 白名单（不在名单内 `validation_failed`）。
     * 属性照 v10「不拒绝」：只保留 `analytics.event_prop_keys` 里的键，编码后超过 2048 字节（v10 上限）或
     * `event_props_max_bytes` 时记 `{}`（v10 同样整体换成 `{}`）。
     *
     * ：白名单关闭（出厂）时事件名照 v10 正则、属性全部保留；`$content` 为 v10 请求体顶层的 `mid`/`rid` 与 `path`
     * （`page_leave` 回填停留用）。
     *
     * @param array<string, mixed>                       $props
     * @param array{mid?: int, rid?: int, path?: string} $content
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function recordLegacyEvent(string $ip, string $userAgent, string $sessionId, string $name, array $props, ?AnalyticsVisitor $visitor = null, array $content = []): void
    {
        $cfg = $this->configService->get('analytics');

        $this->guardRate('events', $ip, ['session_id' => $sessionId], $cfg);

        if (!self::eventNameAllowed($name, $cfg)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ((bool) $cfg['events_whitelist']) {
            /** @var array<int, string> $allowedPropKeys */
            $allowedPropKeys = $cfg['event_prop_keys'];
            $props           = array_intersect_key($props, array_flip($allowedPropKeys));
        }
        $json = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || mb_strlen($json, 'UTF-8') > 2048 || strlen($json) > (int) $cfg['event_props_max_bytes']) {
            $json = '{}';
        }

        $visitor ??= new AnalyticsVisitor();
        $regionCode = $this->resolveRegionCode($ip, $cfg);
        $this->sessionLogger->touch($sessionId, null, DeviceCategoryClassifier::classify($userAgent), IpTruncator::truncate($ip), $regionCode, self::sessionExt($userAgent, $visitor, ''));
        $this->eventLogger->log($sessionId, $name, $json, self::eventExt($visitor, $userAgent, $regionCode, $content['mid'] ?? null, $content['rid'] ?? null, $content['path'] ?? null));
    }

    /**
     * 事件名是否可收：白名单打开时只收 `analytics.events`；关闭（出厂）时照 v10 正则。
     *
     * @param array<string, mixed> $cfg
     */
    private static function eventNameAllowed(string $name, array $cfg): bool
    {
        if ((bool) $cfg['events_whitelist']) {
            /** @var array<int, string> $allowedEvents */
            $allowedEvents = $cfg['events'];

            return in_array($name, $allowedEvents, true);
        }

        return preg_match(self::EVENT_CODE_PATTERN, strtolower($name)) === 1;
    }

    /**
     * 会话扩展段（v10 `AnalyticsServerTracker::upsertSession()` 的字段）。`$path` 非空表示这是一次浏览触达（计入浏览数与落地/离开路径）。
     *
     * @return array<string, int|string>
     */
    private static function sessionExt(string $userAgent, AnalyticsVisitor $visitor, string $path, string $appVersion = ''): array
    {
        return [
            'visitor_id'  => $visitor->visitorId,
            'user_id'     => $visitor->userId,
            'device_type' => AnalyticsUa::device($userAgent),
            'os'          => AnalyticsUa::os($userAgent),
            'browser'     => AnalyticsUa::browser($userAgent),
            'app_version' => mb_substr($appVersion, 0, 32),
            'path'        => $path,
        ];
    }

    /**
     * 浏览扩展段。`prev_path` 只在调用方显式给出时带上（v10 兼容接口），否则落库时由 `StatPvFlusher` 按同会话上一条浏览补。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, int|string>
     */
    private static function pvExt(AnalyticsVisitor $visitor, array $data): array
    {
        $ext = [
            'visitor_id'   => $visitor->visitorId,
            'user_id'      => $visitor->userId,
            'type_id'      => is_numeric($data['type_id'] ?? null) ? max(0, (int) $data['type_id']) : 0,
            'referer_host' => is_string($data['referer_host'] ?? null) ? mb_substr($data['referer_host'], 0, 255) : '',
            'request_host' => is_string($data['request_host'] ?? null) ? mb_substr($data['request_host'], 0, 255) : '',
        ];
        $prev = $data['prev_path'] ?? null;
        if (is_string($prev) && $prev !== '') {
            $ext['prev_path'] = mb_substr($prev, 0, 512);
        }

        return $ext;
    }

    /**
     * 事件扩展段（v10 `Analytics::event()` 的列）。`path` 只有离开页事件需要（`StatEventFlusher` 回填停留）。
     *
     * @return array<string, int|string>
     */
    private static function eventExt(AnalyticsVisitor $visitor, string $userAgent, string $regionCode, mixed $mid, mixed $rid, mixed $path): array
    {
        return [
            'visitor_id'  => $visitor->visitorId,
            'user_id'     => $visitor->userId,
            'device_type' => AnalyticsUa::device($userAgent),
            'region_code' => $regionCode,
            'mid'         => is_numeric($mid) ? max(0, (int) $mid) : 0,
            'rid'         => is_numeric($rid) ? max(0, (int) $rid) : 0,
            'path'        => is_string($path) ? mb_substr($path, 0, 255) : '',
        ];
    }

    /**
     * 照 v10 `Analytics::guardAnalyticsWrite()`（`application/api/controller/Analytics.php:298-310`）：
     * 先按来源 IP 消费 `rate_limit_ip`，请求体带了 `session_id`（v10 `visitor_id` 非空）再按访客消费
     * `rate_limit_visitor`；域名带端点名，两个端点各自计数（v10 键里的 `action`）。上限 0 = 不限，
     * 由 `SocialRateLimiter::assert()` 的 `$max <= 0` 放行（v10 `consumeAnalyticsRate()` `limit <= 0`）。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $cfg
     *
     * @throws ApiException too_many_requests
     */
    private function guardRate(string $action, string $ip, array $data, array $cfg): void
    {
        $window = (int) $cfg['rate_window_sec'];

        $this->rateLimiter->assert('analytics_' . $action, ClientIp::rateLimitBucket($ip), (int) $cfg['rate_limit_ip'], $window);

        $sessionId = $data['session_id'] ?? null;
        if (is_string($sessionId) && $sessionId !== '') {
            $this->rateLimiter->assert('analytics_' . $action . '_visitor', $sessionId, (int) $cfg['rate_limit_visitor'], $window);
        }
    }

    /**
     * @param mixed                $event
     * @param array<string, mixed> $cfg   `config.analytics`
     *
     * @return array{name: string, properties_json: string, properties: array<mixed>}
     *
     * @throws ApiException validation_failed
     */
    private function validateAndEncodeEvent(mixed $event, array $cfg, int $maxPropBytes): array
    {
        if (!is_array($event) || !isset($event['name']) || !is_string($event['name'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $name = $event['name'];
        if (!self::eventNameAllowed($name, $cfg)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var mixed $properties */
        $properties = $event['properties'] ?? [];
        if (!is_array($properties)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ((bool) $cfg['events_whitelist']) {
            /** @var array<int, string> $allowedPropKeys */
            $allowedPropKeys = $cfg['event_prop_keys'];
            foreach (array_keys($properties) as $key) {
                if (!is_string($key) || !in_array($key, $allowedPropKeys, true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        $propertiesJson = (string) json_encode($properties, JSON_THROW_ON_ERROR);
        if (strlen($propertiesJson) > $maxPropBytes) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['name' => $name, 'properties_json' => $propertiesJson, 'properties' => $properties];
    }

    /**
     * v10 `AnalyticsServerTracker::regionEnabled()` + `AnalyticsRegion::resolve()`：开关关闭、非法 IP、
     * 内网/保留段、库异常一律空串；否则返回省份简码（库外为空串）。
     *
     * @param array<string, mixed> $cfg `config.analytics`
     */
    private function resolveRegionCode(string $ip, array $cfg): string
    {
        if (!(bool) ($cfg['track_region'] ?? false)) {
            return '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return '';
        }

        try {
            return $this->ipRegionService->provinceCode($ip);
        } catch (Throwable $e) {
            Log::record('stat_session 解析 IP 归属失败（不影响上报本身）：' . $e->getMessage(), 'warning');

            return '';
        }
    }

    private function resolveSessionId(mixed $raw): string
    {
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        return SessionIdGenerator::generate();
    }
}
