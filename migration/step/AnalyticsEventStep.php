<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\AnalyticsMap;
use migration\support\Convert;

/**
 * `mac_analytics_event` → `stat_event`。保留 `analytics_event_id` 为 `id`。
 *
 * - `session_id` 同 {@see AnalyticsPageviewStep}；`event_name` = `event_code`；`created_at` = `ts`。
 * - `properties` = `props`：合法 JSON 原样，其它文本包成 JSON 字符串，空串写 NULL。
 * - `region_code` 换成省份简码（同 {@see AnalyticsSessionStep}），对应不上的记空，汇总报 info。
 */
final class AnalyticsEventStep extends IdKeyedCopyStep
{
    use AnalyticsSessionLookup;
    use OptionalV10Source;

    private int $unmapped = 0;

    public function name(): string
    {
        return 'analytics_event';
    }

    protected function sourceTable(): string
    {
        return 'analytics_event';
    }

    protected function sourceIdColumn(): string
    {
        return 'analytics_event_id';
    }

    protected function targetTable(): string
    {
        return 'stat_event';
    }

    protected function transform(array $row, Report $report): array
    {
        $region = AnalyticsMap::regionCode((string) $row['region_code']);
        if ($region === '' && trim((string) $row['region_code']) !== '') {
            $this->unmapped++;
        }

        return [
            'id'          => (int) $row['analytics_event_id'],
            'session_id'  => $this->sessionKeyOf((int) $row['session_id']),
            'event_name'  => mb_substr((string) $row['event_code'], 0, 60),
            'properties'  => self::legacyJson((string) $row['props'])[0],
            'created_at'  => Convert::unixToDatetime((int) $row['ts']),
            'visitor_id'  => (string) $row['visitor_id'],
            'user_id'     => (int) $row['user_id'],
            'device_type' => (string) $row['device_type'],
            'region_code' => $region,
            'mid'         => (int) $row['mid'],
            'rid'         => (int) $row['rid'],
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'session_id'  => (string) $row['session_id'],
            'event_name'  => (string) $row['event_name'],
            'properties'  => self::normalizeJson($row['properties']),
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
            'visitor_id'  => (string) $row['visitor_id'],
            'user_id'     => (int) $row['user_id'],
            'device_type' => (string) $row['device_type'],
            'region_code' => (string) $row['region_code'],
            'mid'         => (int) $row['mid'],
            'rid'         => (int) $row['rid'],
        ];
    }

    protected function finish(Report $report): void
    {
        if ($this->sessionMissing > 0) {
            $report->info($this->name(), ReportCode::ANALYTICS_SESSION_MISSING, 'mac_analytics_event', 0, "{$this->sessionMissing} 条事件的会话在 v10 已不存在，session_id 记空");
        }
        if ($this->unmapped > 0) {
            $report->info($this->name(), ReportCode::ANALYTICS_REGION_UNMAPPED, 'mac_analytics_event', 0, "{$this->unmapped} 条事件的地区对应不上省份简码，记空");
        }
        $this->sessionMissing = 0;
        $this->unmapped       = 0;
    }
}
