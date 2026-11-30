<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\AnalyticsMap;
use migration\support\Convert;

/**
 * `mac_analytics_pageview` → `stat_pv`。保留 `analytics_pageview_id` 为 `id`。
 *
 * - `session_id`：v10 存会话表自增主键，换成会话键（{@see AnalyticsSessionLookup}）；会话已不存在的记空，汇总报 info。
 * - `route` = `path`（截到 255）；`content_ref` 由 `mid`+`rid` 拼成 `vod:1` 之类，非内容页为空；`created_at` = `ts`。
 */
final class AnalyticsPageviewStep extends IdKeyedCopyStep
{
    use AnalyticsSessionLookup;
    use OptionalV10Source;

    public function name(): string
    {
        return 'analytics_pageview';
    }

    protected function sourceTable(): string
    {
        return 'analytics_pageview';
    }

    protected function sourceIdColumn(): string
    {
        return 'analytics_pageview_id';
    }

    protected function targetTable(): string
    {
        return 'stat_pv';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'           => (int) $row['analytics_pageview_id'],
            'session_id'   => $this->sessionKeyOf((int) $row['session_id']),
            'route'        => mb_substr((string) $row['path'], 0, 255),
            'content_ref'  => AnalyticsMap::contentRef((int) $row['mid'], (int) $row['rid']),
            'created_at'   => Convert::unixToDatetime((int) $row['ts']),
            'visitor_id'   => (string) $row['visitor_id'],
            'user_id'      => (int) $row['user_id'],
            'type_id'      => (int) $row['type_id'],
            'stay_ms'      => (int) $row['stay_ms'],
            'prev_path'    => (string) $row['prev_path'],
            'referer_host' => (string) $row['referer_host'],
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'session_id'   => (string) $row['session_id'],
            'route'        => (string) $row['route'],
            'content_ref'  => (string) $row['content_ref'],
            'created_at'   => $row['created_at'] === null ? null : (string) $row['created_at'],
            'visitor_id'   => (string) $row['visitor_id'],
            'user_id'      => (int) $row['user_id'],
            'type_id'      => (int) $row['type_id'],
            'stay_ms'      => (int) $row['stay_ms'],
            'prev_path'    => (string) $row['prev_path'],
            'referer_host' => (string) $row['referer_host'],
        ];
    }

    protected function finish(Report $report): void
    {
        if ($this->sessionMissing > 0) {
            $report->info($this->name(), ReportCode::ANALYTICS_SESSION_MISSING, 'mac_analytics_pageview', 0, "{$this->sessionMissing} 条浏览的会话在 v10 已不存在，session_id 记空");
        }
        $this->sessionMissing = 0;
    }
}
