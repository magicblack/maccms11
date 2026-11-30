<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\service\plugin\kanjutheme\WatchCalendarService;
use app\Request;
use think\Response;

/**
 * 追剧日历页：SSR 数据来自 WatchCalendarService（与 watch-calendar API 同源快照）。
 */
final class Calendar extends Base
{
    public function index(Request $request): Response
    {
        $today     = date('Y-m-d');
        $dateParam = trim((string) $request->param('date', ''));
        $weekParam = trim((string) $request->param('week', ''));
        $sortParam = (string) $request->param('sort', 'heat');
        $sort      = $sortParam === 'year' ? 'year' : 'heat';

        $weekArg = $weekParam !== '' ? $weekParam : 'current';
        if ($weekParam === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam) === 1) {
            $weekArg = $dateParam;
        }

        /** @var WatchCalendarService $svc */
        $svc = app(WatchCalendarService::class);

        try {
            $summary = $svc->summary($weekArg);
        } catch (\Throwable $e) {
            return $this->renderEmptyWeek($today, $dateParam);
        }

        $weekStart = (string) ($summary['week_start_date'] ?? '');
        if ($weekStart === '') {
            return $this->renderEmptyWeek($today, $dateParam);
        }

        $selected = $dateParam;
        if ($selected === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selected)) {
            $selected = $today;
        }

        $cal = $svc->calendar([
            'week'  => $weekStart,
            'date'  => $selected,
            'kind'  => 'all',
            'sort'  => $sort,
            'limit' => 12,
        ]);

        $counts = [];
        foreach ($summary['days'] ?? [] as $dayRow) {
            $counts[] = (int) ($dayRow['total'] ?? 0);
        }
        while (count($counts) < 7) {
            $counts[] = 0;
        }

        $dayRow   = ($cal['days'] ?? [])[0] ?? null;
        $channels = (is_array($dayRow) && is_array($dayRow['channels'] ?? null)) ? $dayRow['channels'] : [];
        $groups   = [];
        foreach ($channels as $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $items = [];
            foreach ($ch['preview'] ?? [] as $row) {
                if (is_array($row)) {
                    $items[] = $this->mapPreviewItem($row);
                }
            }
            $groups[] = [
                'name'   => (string) ($ch['name'] ?? ''),
                'shown'  => count($items),
                'total'  => (int) ($ch['total'] ?? count($items)),
                'items'  => $items,
                'kind'   => (string) ($ch['key'] ?? ''),
                'cursor' => (string) ($ch['cursor'] ?? ''),
            ];
        }

        // 本日共 N = 四列 total 相加含热播（summary/calendar.total 同源）；禁止整周求和兜底
        $dayTotal = 0;
        if (is_array($dayRow) && isset($dayRow['total'])) {
            $dayTotal = (int) $dayRow['total'];
        } else {
            foreach ($summary['days'] ?? [] as $sDay) {
                if ((string) ($sDay['date'] ?? '') === $selected) {
                    $dayTotal = (int) ($sDay['total'] ?? 0);
                    break;
                }
            }
        }

        $prevWeek   = self::shiftDate($weekStart, -7);
        $nextWeek   = self::shiftDate($weekStart, 7);
        $thisMonday = self::mondayOf($today);

        return $this->render('updates/index', [
            'cal_counts'     => $counts,
            'cal_selected'   => $selected,
            'cal_week_start' => $weekStart,
            'cal_prev_week'  => $prevWeek,
            'cal_next_week'  => $nextWeek,
            'cal_this_week'  => $thisMonday,
            'cal_sort'       => $sort,
            'groups'         => $groups,
            'day_total'      => $dayTotal,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function mapPreviewItem(array $row): array
    {
        $year = (int) ($row['year'] ?? 0);
        $ep   = trim((string) ($row['latest_episode_label'] ?? ''));
        $kind = (string) ($row['content_kind'] ?? '');
        $vid  = (int) ($row['vod_id'] ?? 0);

        $bits = [];
        if ($year > 0) {
            $bits[] = (string) $year;
        }
        if ($ep !== '') {
            $bits[] = $ep;
        }

        // 文案（类型名 / 本周更新 / 查看剧集）在 updates/index.twig 用 T.t 九语渲染，不在此硬编码中文
        return [
            'id'     => $vid,
            'title'  => (string) ($row['title'] ?? ''),
            'name'   => (string) ($row['title'] ?? ''),
            'pic'    => (string) ($row['poster_url'] ?? ''),
            'meta'   => $bits !== [] ? implode(' · ', $bits) : '',
            'kind'   => $kind !== '' ? $kind : 'series',
            'update' => $ep,
            'year'   => $year,
        ];
    }


    private function renderEmptyWeek(string $today, string $dateParam): Response
    {
        $monday   = self::mondayOf($today);
        $selected = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam) === 1 ? $dateParam : $today;

        return $this->render('updates/index', [
            'cal_counts'     => array_fill(0, 7, 0),
            'cal_selected'   => $selected,
            'cal_week_start' => $monday,
            'cal_prev_week'  => self::shiftDate($monday, -7),
            'cal_next_week'  => self::shiftDate($monday, 7),
            'cal_this_week'  => $monday,
            'cal_sort'       => 'heat',
            'groups'         => [],
            'day_total'      => 0,
        ]);
    }

    private static function shiftDate(string $ymd, int $days): string
    {
        return (new \DateTimeImmutable($ymd))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    private static function mondayOf(string $ymd): string
    {
        $date = new \DateTimeImmutable($ymd);

        return $date->modify(sprintf('-%d days', (int) $date->format('N') - 1))->format('Y-m-d');
    }
}
