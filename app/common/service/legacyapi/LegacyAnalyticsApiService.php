<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\analytics\AnalyticsIngestService;
use app\common\service\analytics\AnalyticsVisitor;
use app\common\service\analytics\StatRollupService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use InvalidArgumentException;
use think\Response;

/**
 * v10 `api.php/analytics/<session|pageview|event|aggregate>`（`application/api/controller/Analytics.php`，）。
 *
 * v11 的埋点只有一条写入路径：{@see AnalyticsIngestService} → Valkey 缓冲 → `stat_session`/`stat_pv`/`stat_event`（v10 的
 * `analytics_*` 三张明细表在 v11 只保留历史数据）。本类只把 v10 字段翻译过去：
 *
 * - v10 `session_key`（客户端生成，最长 64）→ v11 会话 id `md5('v10:' . session_key)`：32 位十六进制满足 v11 格式，同一个
 *   key 恒得同一个 id，pageview/event 能挂回 session 建立的那个会话；没给 `session_key` 的 pageview/event 另起一个随机会话
 *   （v10 记 `session_id=0`，即不挂任何会话）。
 * - `pageview`：`path` → `route`，`mid`+`rid` → `content_ref`（`vod:1` 形态），`referer_host` → 来源与 `referer_host`，
 *   `type_id`/`prev_path` 原样。
 * - 访客取请求体 `visitor_id`、会员取当前登录会员（v10 凭证），`session` 另收 `app_version`，`event` 另收顶层 `mid`/`rid`/`path`
 *   。
 * - 校验错与限频照 v10 字面量：`{"code":0,"msg":"session_key required"}`、`path required`、`path invalid`、
 *   `event_code required`、`event_code invalid`、`rate limit exceeded`。
 *
 * 偏离（类别 1，计划第二节第 3～6 条）：成功信封里的 `session_id`/`pageview_id`/`event_id` 恒为 0（写入走缓冲，请求内没有
 * 自增 id；v10 前端只看 `code`）；`session` 不收客户端上报的浏览数/时长/落地与离开路径/跳出/起止时刻（v10 凭任意 `session_key`
 * 即可匿名改写这些计数，v11 由服务端按浏览聚合， 偏离类别 2）；`aggregate` 的 `mode=day` 一律
 * `day mode requires admin`（v11 后台无 Cookie 会话，日汇总由 `stat:rollup` 定时任务做）。
 */
final class LegacyAnalyticsApiService extends AbstractLegacyThemeAjaxService
{
    /** v10 `pageview.mid` → v11 `content_ref` 前缀（站内模块号，同 `user_record.mid`）。 */
    private const MID_KINDS = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly AnalyticsIngestService $ingestService,
        private readonly StatRollupService $rollupService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'session'   => $this->session($request),
            'pageview'  => $this->pageview($request),
            'event'     => $this->event($request),
            'aggregate' => $this->aggregate($request),
            default     => null,
        };
    }

    private function session(Request $request): Response
    {
        $payload    = self::payload($request);
        $sessionKey = self::str($payload, 'session_key', 64);
        if ($sessionKey === '') {
            return self::error('session_key required');
        }

        return $this->guarded(function () use ($request, $payload, $sessionKey): Response {
            $channel = self::str($payload, 'channel', 64);
            $this->ingestService->touchLegacySession(ClientIp::resolve($request), self::userAgent($request), self::sessionId($sessionKey), $channel === '' ? null : $channel, $this->visitor($request, $payload), self::str($payload, 'app_version', 32));

            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => ['session_id' => 0]]);
        });
    }

    private function pageview(Request $request): Response
    {
        $payload = self::payload($request);
        $path    = self::str($payload, 'path', 512);
        if ($path === '') {
            return self::error('path required');
        }
        if (preg_match('/[\x00-\x1F]/', $path) === 1 || preg_match('#^[/A-Za-z0-9_\-.\?\&=%:+]+$#', $path) !== 1) {
            return self::error('path invalid');
        }

        return $this->guarded(function () use ($request, $payload, $path): Response {
            $mid    = self::int($payload, 'mid');
            $rid    = self::int($payload, 'rid');
            $source = self::str($payload, 'referer_host', 255);
            $data   = [
                'route'        => mb_substr($path, 0, 255),
                'content_ref'  => isset(self::MID_KINDS[$mid]) && $rid > 0 ? self::MID_KINDS[$mid] . ':' . $rid : '',
                'type_id'      => self::int($payload, 'type_id'),
                'prev_path'    => self::str($payload, 'prev_path', 512),
                'referer_host' => mb_substr($source, 0, 255),
            ];
            if ($source !== '') {
                $data['source'] = $source;
            }
            $sessionKey = self::str($payload, 'session_key', 64);
            if ($sessionKey !== '') {
                $data['session_id'] = self::sessionId($sessionKey);
            }
            $this->ingestService->recordPv(ClientIp::resolve($request), self::userAgent($request), $data, $this->visitor($request, $payload), null, $request);

            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => ['pageview_id' => 0]]);
        });
    }

    private function event(Request $request): Response
    {
        $payload   = self::payload($request);
        $eventCode = self::str($payload, 'event_code', 48);
        if ($eventCode === '') {
            return self::error('event_code required');
        }
        if (preg_match('/^[a-z0-9_:\-\.]{1,48}$/', strtolower($eventCode)) !== 1) {
            return self::error('event_code invalid');
        }

        return $this->guarded(function () use ($request, $payload, $eventCode): Response {
            $sessionKey = self::str($payload, 'session_key', 64);
            $props      = is_array($payload['props'] ?? null) ? $payload['props'] : [];
            /** @var array<string, mixed> $props */
            try {
                $this->ingestService->recordLegacyEvent(
                    ClientIp::resolve($request),
                    self::userAgent($request),
                    $sessionKey === '' ? bin2hex(random_bytes(16)) : self::sessionId($sessionKey),
                    $eventCode,
                    $props,
                    $this->visitor($request, $payload),
                    ['mid' => self::int($payload, 'mid'), 'rid' => self::int($payload, 'rid'), 'path' => self::str($payload, 'path', 255)],
                );
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::ValidationFailed) {
                    return self::error('event_code invalid');
                }
                throw $e;
            }

            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => ['event_id' => 0]]);
        });
    }

    /**
     * v10 `Analytics::aggregate()`（`Analytics.php:216-246`）：只收 POST，按 IP 60 秒 3 次、全站 60 秒 10 次限频（先于一切），
     * `mode` 非 `day` 一律按 `hour`；`hour` 重算 `date`（缺省为上一个整点）所在小时，成功
     * `{"code":1,"msg":"hour aggregated","hour":"Y-m-d H:00:00"}`，`date` 解析不了时 `{"code":0,"msg":"invalid hour"}`。
     */
    private function aggregate(Request $request): Response
    {
        if (!$request->isPost()) {
            return self::error('method not allowed');
        }

        try {
            $this->rateLimiter->assert('analytics_aggregate', 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request)), 3, 60);
            $this->rateLimiter->assert('analytics_aggregate', 'global', 10, 60);
        } catch (ApiException $e) {
            if ($e->code() === ErrorCode::TooManyRequests) {
                return self::error('rate limit exceeded');
            }
            throw $e;
        }

        $params = self::params($request);
        if (strtolower(self::str($params, 'mode', 16)) === 'day') {
            return self::error('day mode requires admin');
        }

        $date = self::str($params, 'date', 32);
        try {
            $result = $this->rollupService->rollupHour($date === '' ? null : $date);
        } catch (InvalidArgumentException) {
            return self::error('invalid hour');
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'hour aggregated', 'hour' => $result['bucket_start']]);
    }

    /**
     * 写入类动作的限频：Service 抛 `too_many_requests` 时照 v10 回 `rate limit exceeded`。
     *
     * @param \Closure(): Response $write
     */
    private function guarded(\Closure $write): Response
    {
        try {
            return $write();
        } catch (ApiException $e) {
            if ($e->code() === ErrorCode::TooManyRequests) {
                return self::error('rate limit exceeded');
            }
            throw $e;
        }
    }

    /**
     * v10 `payload()`：有请求参数就用参数，否则把原始请求体当 JSON 解析（`navigator.sendBeacon` 发的是 JSON 正文）。
     *
     * @return array<string, mixed>
     */
    private static function payload(Request $request): array
    {
        $params = self::params($request);
        if ($params !== []) {
            return $params;
        }
        $json = json_decode((string) $request->getContent(), true);

        return is_array($json) ? $json : [];
    }

    /**
     * v10：访客取请求体 `visitor_id`（beacon 读 Cookie `mac_ana_vid` 后上报），会员取当前登录会员（v10 读 `user_id` Cookie；
     * v11 按 v10 凭证校验后的会员）。
     *
     * @param array<string, mixed> $payload
     */
    private function visitor(Request $request, array $payload): AnalyticsVisitor
    {
        return new AnalyticsVisitor(self::str($payload, 'visitor_id', 64), $this->support->currentUserId($request));
    }

    private static function userAgent(Request $request): string
    {
        $ua = $request->header('user-agent', '');

        return is_string($ua) ? $ua : '';
    }

    /** v10 会话 key → v11 会话 id（32 位十六进制，见类文档）。 */
    private static function sessionId(string $sessionKey): string
    {
        return md5('v10:' . $sessionKey);
    }

    /**
     * v10 `strVal()`：trim 后截到 `$max` 个字符（v10 另做 `mac_filter_xss`；这些值在 v11 只进统计表，后台输出时转义）。
     *
     * @param array<string, mixed> $src
     */
    private static function str(array $src, string $key, int $max): string
    {
        $value = is_scalar($src[$key] ?? null) ? trim((string) $src[$key]) : '';

        return $value === '' ? '' : mb_substr($value, 0, $max);
    }

    /** @param array<string, mixed> $src */
    private static function int(array $src, string $key): int
    {
        return is_scalar($src[$key] ?? null) ? max(0, (int) $src[$key]) : 0;
    }

    private static function error(string $msg): Response
    {
        return LegacyApiEnvelope::raw(['code' => 0, 'msg' => $msg]);
    }
}
