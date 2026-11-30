<?php

declare(strict_types=1);

namespace app\common\service\analytics;

/**
 * 一次统计上报的访客与会员。由入口（服务端页面采集、`/api/pv`、`/api/events`、
 * v10 兼容接口）各自解析后交给 {@see AnalyticsIngestService}。
 */
final class AnalyticsVisitor
{
    /** v10 访客 Cookie 名（`AnalyticsServerTracker::VISITOR_COOKIE`、`analytics_beacon.js`），升级站点的老访客沿用原标识。 */
    public const COOKIE = 'mac_ana_vid';

    public readonly string $visitorId;

    public readonly int $userId;

    public function __construct(mixed $visitorId = '', int $userId = 0)
    {
        $this->visitorId = self::normalize($visitorId);
        $this->userId    = max(0, $userId);
    }

    /** 只收 `^[A-Za-z0-9_-]{1,64}$`（v10 生成的 `v_` + 随机串与 beacon 的 `v_` + base36 都在其内），其它记空串。 */
    public static function normalize(mixed $visitorId): string
    {
        return is_string($visitorId) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $visitorId) === 1 ? $visitorId : '';
    }

    /** v10 `AnalyticsServerTracker::visitorId()`：`v_` + 16 位随机。 */
    public static function generate(): string
    {
        return 'v_' . bin2hex(random_bytes(8));
    }
}
