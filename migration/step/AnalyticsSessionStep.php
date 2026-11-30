<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\AnalyticsMap;

/**
 * `mac_analytics_session` → `stat_session`。保留 `session_id` 为 `id`。
 *
 * - `session_key` 不超过 32 位原样写 `session_id`，超过的写 md5（v10 旧接口客户端可报到 64 位，v11 列宽 32），汇总报 info。
 * - `region_code`：v10 存省份汉字名，换成 v11 简码；对应不上的记空，汇总报 info。
 * - v10 不存 IP，`ip_truncated` 记空；`device_category` 由 `device_type` 推出（web→desktop，h5/android/ios→mobile）。
 */
final class AnalyticsSessionStep extends IdKeyedCopyStep
{
    use OptionalV10Source;

    private int $hashed   = 0;
    private int $unmapped = 0;

    public function name(): string
    {
        return 'analytics_session';
    }

    protected function sourceTable(): string
    {
        return 'analytics_session';
    }

    protected function sourceIdColumn(): string
    {
        return 'session_id';
    }

    protected function targetTable(): string
    {
        return 'stat_session';
    }

    protected function transform(array $row, Report $report): array
    {
        $key = (string) $row['session_key'];
        if (strlen($key) > AnalyticsMap::SESSION_KEY_MAX) {
            $this->hashed++;
        }
        $region = AnalyticsMap::regionCode((string) $row['region_code']);
        if ($region === '' && trim((string) $row['region_code']) !== '') {
            $this->unmapped++;
        }
        $started = AnalyticsMap::datetime((int) $row['started_at'], '1970-01-01 00:00:00');

        return [
            'id'              => (int) $row['session_id'],
            'session_id'      => AnalyticsMap::sessionKey($key),
            'first_source'    => mb_substr((string) $row['channel'], 0, 100),
            'device_category' => AnalyticsMap::deviceCategory((string) $row['device_type']),
            'ip_truncated'    => '',
            'region_code'     => $region,
            'started_at'      => $started,
            'ended_at'        => AnalyticsMap::datetime((int) $row['ended_at'], $started),
            'visitor_id'      => (string) $row['visitor_id'],
            'user_id'         => (int) $row['user_id'],
            'device_type'     => (string) $row['device_type'],
            'os'              => (string) $row['os'],
            'browser'         => (string) $row['browser'],
            'app_version'     => (string) $row['app_version'],
            'entry_path'      => (string) $row['entry_path'],
            'exit_path'       => (string) $row['exit_path'],
            'page_count'      => (int) $row['page_count'],
            'duration_sec'    => (int) $row['duration_sec'],
            'is_bounce'       => (int) $row['is_bounce'],
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'session_id'      => (string) $row['session_id'],
            'first_source'    => (string) $row['first_source'],
            'device_category' => (string) $row['device_category'],
            'ip_truncated'    => (string) $row['ip_truncated'],
            'region_code'     => (string) $row['region_code'],
            'started_at'      => (string) $row['started_at'],
            'ended_at'        => (string) $row['ended_at'],
            'visitor_id'      => (string) $row['visitor_id'],
            'user_id'         => (int) $row['user_id'],
            'device_type'     => (string) $row['device_type'],
            'os'              => (string) $row['os'],
            'browser'         => (string) $row['browser'],
            'app_version'     => (string) $row['app_version'],
            'entry_path'      => (string) $row['entry_path'],
            'exit_path'       => (string) $row['exit_path'],
            'page_count'      => (int) $row['page_count'],
            'duration_sec'    => (int) $row['duration_sec'],
            'is_bounce'       => (int) $row['is_bounce'],
        ];
    }

    protected function finish(Report $report): void
    {
        if ($this->hashed > 0) {
            $report->info($this->name(), ReportCode::ANALYTICS_KEY_HASHED, 'mac_analytics_session', 0, "{$this->hashed} 个会话键超过 32 位，存 md5");
        }
        if ($this->unmapped > 0) {
            $report->info($this->name(), ReportCode::ANALYTICS_REGION_UNMAPPED, 'mac_analytics_session', 0, "{$this->unmapped} 个会话的地区对应不上省份简码，记空");
        }
        $this->hashed   = 0;
        $this->unmapped = 0;
    }
}
