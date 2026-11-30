<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\IpRegionService;
use think\facade\Db;

/**
 * `GET /admin/analytics/{overview,timeseries,retention,events}` 的业务
 * 逻辑（阶段 16「AI 与数据分析」计划任务包 16B，取舍 6：「聚合一律预
 * 计算，后台只读聚合表；任何需要扫原始明细的后台查询都要带时间范围
 * 上限，超范围返回 422」）。
 *
 * 四个方法**只读** `stat_hour`/`stat_day`/`stat_retention` 三张聚合表，
 * 从不查询 `stat_session`/`stat_pv`/`stat_event` 三张原始明细表——聚合
 * 早在 `stat:rollup`/`stat:retention` 两个命令里预计算完毕，本类不做
 * 任何即席扫描。
 * 第五个方法 `dimensions()`同样只读预计算聚合表 `stat_day_dim`。
 *
 * **时间范围上限是拒绝式**（`from`/`to` 跨度超限直接 422
 * `validation_failed`，不放行后再截断），写法与既有
 * `MailService::adminListLogs()`「区间不超过 90 天」同一模式：
 * `from`/`to` 必须成对出现、`to >= from`、跨度不超过对应上限。
 *
 * **字段口径**（与 `docs/contracts/admin-analytics.md` 完全一致）：
 * - `bounce_rate`/`retention_rate` **均不落库存储**，由本类按需现算
 *   （`bounce_session_count`/`session_count`、`returned_count`/
 *   `cohort_size`），分母为 0 时按 0 处理，避免除零。
 * - `overview` 的 `uv_count` 是区间内逐日 `stat_day.uv_count` 之和，
 *   **不是整个区间去重后的独立访客数**——去重口径不支持跨天合并
 *   （已知限制，见类文档尾部）。`bounce_rate` 在区间级别是精确的
 *   加权平均（`sum(bounce_session_count)/sum(session_count)`），
 *   与 `uv_count` 的近似性质不同，见交付报告说明。
 */
final class AnalyticsQueryService
{
    public const OVERVIEW_MAX_RANGE_DAYS        = 366;
    public const TIMESERIES_MAX_RANGE_DAYS_HOUR = 31;
    public const TIMESERIES_MAX_RANGE_DAYS_DAY  = 366;
    public const RETENTION_MAX_RANGE_DAYS       = 366;
    public const DIMENSION_MAX_RANGE_DAYS       = 366;
    /** v10 `Analytics::buildReportDataUncached()` 的 `limit(10)`。 */
    public const DIMENSION_TOP_N = 10;

    /**
     * `GET /admin/analytics/overview`：`from`/`to`（均为 `Y-m-d`，闭区间）
     * 内 `stat_day` 逐日求和。
     *
     * ：`stat_day` 次日 00:05 才写入前一天，区间内**没有 `stat_day` 行的日期**（典型是今天）改用该日
     * `stat_hour` 行求和补上，否则只查今天时卡片恒为 0、含今天的区间静默少算今天。补算日的 UV 是逐小时 UV 之和
     * （高于日去重值），跳出数可能偏高；某日有了 `stat_day` 行就只取它，不与小时行叠加。口径见
     * `docs/contracts/admin-analytics.md`「overview 对尚无日聚合的日期用小时聚合补算」。
     *
     * @return array{from: string, to: string, pv_count: int, uv_count: int, session_count: int, bounce_session_count: int, bounce_rate: float, event_counts: array<string, int>}
     *
     * @throws ApiException validation_failed（区间非法或超过上限）
     */
    public function overview(string $from, string $to): array
    {
        self::assertRange($from, $to, self::OVERVIEW_MAX_RANGE_DAYS);

        /** @var array<int, array{bucket_date:string,pv_count:int,uv_count:int,session_count:int,bounce_session_count:int,event_counts:?string}> $rows */
        $rows = Db::name('stat_day')
            ->where('bucket_date', '>=', $from)
            ->where('bucket_date', '<=', $to)
            ->select()
            ->toArray();

        $rows = array_merge($rows, self::hourRowsForDaysWithoutDayRow($from, $to, $rows));

        $pv          = $uv = $session = $bounce = 0;
        $eventCounts = [];
        foreach ($rows as $row) {
            $pv      += (int) $row['pv_count'];
            $uv      += (int) $row['uv_count'];
            $session += (int) $row['session_count'];
            $bounce  += (int) $row['bounce_session_count'];
            self::mergeEventCounts($eventCounts, $row['event_counts']);
        }

        return [
            'from'                 => $from,
            'to'                   => $to,
            'pv_count'             => $pv,
            'uv_count'             => $uv,
            'session_count'        => $session,
            'bounce_session_count' => $bounce,
            'bounce_rate'          => self::rate($bounce, $session),
            'event_counts'         => $eventCounts,
        ];
    }

    /**
     * `GET /admin/analytics/timeseries`：按 `granularity` 读 `stat_hour`/
     * `stat_day`，`from`/`to` 均为 `Y-m-d`（hour 粒度覆盖当天全部 24 个
     * bucket）。
     *
     * @return array<int, array{bucket: string, pv_count: int, uv_count: int, session_count: int, bounce_session_count: int, bounce_rate: float}>
     *
     * @throws ApiException validation_failed
     */
    public function timeseries(string $granularity, string $from, string $to): array
    {
        $maxDays = $granularity === 'hour' ? self::TIMESERIES_MAX_RANGE_DAYS_HOUR : self::TIMESERIES_MAX_RANGE_DAYS_DAY;
        self::assertRange($from, $to, $maxDays);

        $rows = self::selectBucketRows($granularity, $from, $to);

        return array_map(static function (array $row) use ($granularity): array {
            $session = (int) $row['session_count'];
            $bounce  = (int) $row['bounce_session_count'];

            return [
                'bucket'               => $granularity === 'hour' ? (string) $row['bucket_start'] : (string) $row['bucket_date'],
                'pv_count'             => (int) $row['pv_count'],
                'uv_count'             => (int) $row['uv_count'],
                'session_count'        => $session,
                'bounce_session_count' => $bounce,
                'bounce_rate'          => self::rate($bounce, $session),
            ];
        }, $rows);
    }

    /**
     * `GET /admin/analytics/events`：按 `granularity` 读取每个 bucket 的
     * `event_counts`，`event_name` 指定时只返回该事件名这一个键（各
     * bucket 统一带上这个键，缺失记 0，便于前端画图不需要自己补零）。
     *
     * @return array<int, array{bucket: string, event_counts: array<string, int>}>
     *
     * @throws ApiException validation_failed
     */
    public function events(string $granularity, string $from, string $to, ?string $eventName): array
    {
        $maxDays = $granularity === 'hour' ? self::TIMESERIES_MAX_RANGE_DAYS_HOUR : self::TIMESERIES_MAX_RANGE_DAYS_DAY;
        self::assertRange($from, $to, $maxDays);

        $rows = self::selectBucketRows($granularity, $from, $to);

        return array_map(static function (array $row) use ($granularity, $eventName): array {
            $counts = [];
            $raw    = $row['event_counts'] !== null ? json_decode((string) $row['event_counts'], true) : [];
            $raw    = is_array($raw) ? $raw : [];

            if ($eventName !== null) {
                $counts[$eventName] = (int) ($raw[$eventName] ?? 0);
            } else {
                foreach ($raw as $name => $count) {
                    $counts[(string) $name] = (int) $count;
                }
            }

            return [
                'bucket'       => $granularity === 'hour' ? (string) $row['bucket_start'] : (string) $row['bucket_date'],
                'event_counts' => $counts,
            ];
        }, $rows);
    }

    /**
     * `GET /admin/analytics/retention`：`from`/`to`（`Y-m-d`，闭区间）
     * 筛选 `cohort_date`，`intervalDays` 可选精确筛选 `interval_days`。
     *
     * @return array<int, array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int, retention_rate: float}>
     *
     * @throws ApiException validation_failed
     */
    public function retention(string $from, string $to, ?int $intervalDays, string $cohortType = StatRetentionService::COHORT_TYPE): array
    {
        self::assertRange($from, $to, self::RETENTION_MAX_RANGE_DAYS);

        // ：`visitor` = 首访访客留存（stat:retention），`register` = v10 注册会员留存（stat:rollup 日汇总）
        $query = Db::name('stat_retention')
            ->where('cohort_type', $cohortType)
            ->where('cohort_date', '>=', $from)
            ->where('cohort_date', '<=', $to);

        if ($intervalDays !== null) {
            $query->where('interval_days', $intervalDays);
        }

        /** @var array<int, array{cohort_date:string,interval_days:int,cohort_size:int,returned_count:int}> $rows */
        $rows = $query->order('cohort_date', 'asc')->order('interval_days', 'asc')->select()->toArray();

        return array_map(static function (array $row): array {
            $cohortSize    = (int) $row['cohort_size'];
            $returnedCount = (int) $row['returned_count'];

            return [
                'cohort_date'    => (string) $row['cohort_date'],
                'interval_days'  => (int) $row['interval_days'],
                'cohort_size'    => $cohortSize,
                'returned_count' => $returnedCount,
                'retention_rate' => self::rate($returnedCount, $cohortSize),
            ];
        }, $rows);
    }

    /**
     * `GET /admin/analytics/dimensions`：
     * 区间内 `stat_day_dim` 按 `dim_key` 汇总，`pv_count` 降序（同值按 `key` 升序，v10 未定义同值次序）取前
     * {@see self::DIMENSION_TOP_N} 条。`dim_type` 白名单由 `AdminAnalyticsDimensionsValidate` 把关。
     * `name`：region 为省份汉字名（v10 的 `name` 就是汉字名），category 为分类名（键 `type_<id>`），其余维度与 `other` 原样，库里没有的取值回退为 key。
     * 与 `overview` 一样 `uv_count` 是逐日近似 UV 之和，非跨天去重。
     *
     * @return array<int, array{key: string, name: string, pv_count: int, uv_count: int, session_count: int}>
     *
     * @throws ApiException validation_failed（区间非法或超过上限）
     */
    public function dimensions(string $dimType, string $from, string $to): array
    {
        self::assertRange($from, $to, self::DIMENSION_MAX_RANGE_DAYS);

        /** @var \think\db\Query $query */
        $query = Db::name('stat_day_dim');
        /** @var array<int, array{dim_key: string, pv_sum: int|string, uv_sum: int|string, session_sum: int|string}> $rows */
        $rows = $query
            ->fieldRaw('dim_key, SUM(pv_count) AS pv_sum, SUM(uv_count) AS uv_sum, SUM(session_count) AS session_sum')
            ->where('dim_type', $dimType)
            ->where('bucket_date', '>=', $from)
            ->where('bucket_date', '<=', $to)
            ->group('dim_key')
            ->order('pv_sum', 'desc')
            ->order('dim_key', 'asc')
            ->limit(self::DIMENSION_TOP_N)
            ->select()
            ->toArray();

        $typeNames = [];
        if ($dimType === StatReportRollup::DIM_CATEGORY) {
            $ids = array_map(static fn (array $r): int => (int) substr((string) $r['dim_key'], 5), $rows);
            /** @var array<int|string, string> $typeNames */
            $typeNames = $ids === [] ? [] : Db::name('type')->whereIn('id', $ids)->column('name', 'id');
        }

        return array_map(static fn (array $row): array => [
            'key'  => (string) $row['dim_key'],
            'name' => match ($dimType) {
                'region'                       => IpRegionService::PROVINCES[(string) $row['dim_key']] ?? (string) $row['dim_key'],
                StatReportRollup::DIM_CATEGORY => (string) ($typeNames[(int) substr((string) $row['dim_key'], 5)] ?? $row['dim_key']),
                default                        => (string) $row['dim_key'],
            },
            'pv_count'      => (int) $row['pv_sum'],
            'uv_count'      => (int) $row['uv_sum'],
            'session_count' => (int) $row['session_sum'],
        ], $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function selectBucketRows(string $granularity, string $from, string $to): array
    {
        if ($granularity === 'hour') {
            $fromTs = $from . ' 00:00:00';
            $toTs   = date('Y-m-d 00:00:00', (int) strtotime($to . ' +1 day'));

            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name('stat_hour')
                ->where('bucket_start', '>=', $fromTs)
                ->where('bucket_start', '<', $toTs)
                ->order('bucket_start', 'asc')
                ->select()
                ->toArray();

            return $rows;
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('stat_day')
            ->where('bucket_date', '>=', $from)
            ->where('bucket_date', '<=', $to)
            ->order('bucket_date', 'asc')
            ->select()
            ->toArray();

        return $rows;
    }

    /**
     * `overview()` 的补算部分：区间内 `$dayRows` 没有覆盖到的日期，取这些日期的全部 `stat_hour` 行。
     * 只查缺失日期的最早一天 00:00 到最晚一天次日 00:00，再按日期过滤掉已有 `stat_day` 的日子——
     * 两段之间的已覆盖日期也会被查出来，必须靠这一步过滤，否则同一天会被日行和小时行重复计入。
     *
     * @param array<int, array{bucket_date: string}> $dayRows
     *
     * @return array<int, array{pv_count:int,uv_count:int,session_count:int,bounce_session_count:int,event_counts:?string}>
     */
    private static function hourRowsForDaysWithoutDayRow(string $from, string $to, array $dayRows): array
    {
        $covered = [];
        foreach ($dayRows as $row) {
            $covered[substr((string) $row['bucket_date'], 0, 10)] = true;
        }

        $missing = [];
        for ($ts = (int) strtotime($from . ' 00:00:00'), $end = (int) strtotime($to . ' 00:00:00'); $ts <= $end; $ts = (int) strtotime('+1 day', $ts)) {
            $date = date('Y-m-d', $ts);
            if (!isset($covered[$date])) {
                $missing[$date] = true;
            }
        }

        if ($missing === []) {
            return [];
        }

        $dates = array_keys($missing);

        /** @var array<int, array{bucket_start:string,pv_count:int,uv_count:int,session_count:int,bounce_session_count:int,event_counts:?string}> $hourRows */
        $hourRows = Db::name('stat_hour')
            ->where('bucket_start', '>=', $dates[0] . ' 00:00:00')
            ->where('bucket_start', '<', date('Y-m-d 00:00:00', (int) strtotime(end($dates) . ' +1 day')))
            ->select()
            ->toArray();

        return array_values(array_filter(
            $hourRows,
            static fn (array $row): bool => isset($missing[substr((string) $row['bucket_start'], 0, 10)]),
        ));
    }

    /**
     * @param array<string, int> $target
     */
    private static function mergeEventCounts(array &$target, ?string $json): void
    {
        if ($json === null) {
            return;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return;
        }

        foreach ($decoded as $name => $count) {
            $name          = (string) $name;
            $target[$name] = ($target[$name] ?? 0) + (int) $count;
        }
    }

    private static function rate(int $numerator, int $denominator): float
    {
        if ($denominator <= 0) {
            return 0.0;
        }

        return round($numerator / $denominator, 4);
    }

    /**
     * 拒绝式时间范围上限（取舍 6）：`from > to` 或跨度超过 `$maxDays`
     * 一律 422，不放行后截断——同 `MailService::adminListLogs()` 既有
     * 写法。`from`/`to` 均已经过 Validate 层 `date` 格式校验，这里只做
     * 跨字段的顺序与跨度判断。
     *
     * @throws ApiException validation_failed
     */
    private static function assertRange(string $from, string $to, int $maxDays): void
    {
        $fromTs = strtotime($from . ' 00:00:00');
        $toTs   = strtotime($to . ' 00:00:00');

        if ($fromTs === false || $toTs === false || $toTs < $fromTs) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $spanDays = (int) round(($toTs - $fromTs) / 86400) + 1;
        if ($spanDays > $maxDays) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
