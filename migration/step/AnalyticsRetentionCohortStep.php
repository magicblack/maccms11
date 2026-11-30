<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\AnalyticsMap;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * `mac_analytics_retention_cohort` → `stat_retention`，键 `(cohort_date, return_day, cohort_type)` →
 * `(cohort_date, interval_days, cohort_type)`。v10 只写 `cohort_type=register`（注册会员 cohort，`return_day` 1/7/30）。
 *
 * - `returned_count` = `user_cnt`；`cohort_size` 不在 v10 表里，按 v10 `calcRetentionRate()` 的分母现算：
 *   v10 `mac_user` 中 `user_reg_time` 落在 `cohort_date` 当天（含首尾秒）的人数。
 * - v10 若有 `cohort_type=visitor` 的行（与 v11 首访访客留存同名），跳过并逐行报 warn；覆盖保护只看非 visitor 的目标行。
 */
final class AnalyticsRetentionCohortStep extends CompositeKeyedCopyStep
{
    use OptionalV10Source;

    private const VISITOR = 'visitor';

    /** @var array<string, int> cohort_date => v10 当日注册人数 */
    private array $cohortSizes = [];

    public function name(): string
    {
        return 'analytics_retention_cohort';
    }

    protected function sourceTable(): string
    {
        return 'analytics_retention_cohort';
    }

    protected function sourceKeyColumns(): array
    {
        return ['cohort_date', 'return_day', 'cohort_type'];
    }

    protected function targetTable(): string
    {
        return 'stat_retention';
    }

    protected function targetKeyColumns(): array
    {
        return ['cohort_date', 'interval_days', 'cohort_type'];
    }

    protected function targetScope(BaseQuery $query): void
    {
        $query->where('cohort_type', '<>', self::VISITOR);
    }

    protected function transform(array $row, Report $report): ?array
    {
        $date = (string) $row['cohort_date'];
        $key  = $date . ':' . $row['return_day'] . ':' . $row['cohort_type'];
        if ((string) $row['cohort_type'] === self::VISITOR) {
            $report->warn($this->name(), ReportCode::ANALYTICS_COHORT_TYPE_CONFLICT, 'mac_analytics_retention_cohort', $key, 'cohort_type=visitor 与 v11 首访访客留存同名，未迁入');

            return null;
        }
        $computed = AnalyticsMap::datetime((int) $row['updated_at'], $date . ' 00:00:00');

        return [
            'cohort_date'    => $date,
            'interval_days'  => (int) $row['return_day'],
            'cohort_type'    => (string) $row['cohort_type'],
            'cohort_size'    => $this->cohortSize($date),
            'returned_count' => (int) $row['user_cnt'],
            'computed_at'    => $computed,
            'created_at'     => $computed,
            'updated_at'     => $computed,
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'cohort_date'    => (string) $row['cohort_date'],
            'interval_days'  => (int) $row['interval_days'],
            'cohort_type'    => (string) $row['cohort_type'],
            'cohort_size'    => (int) $row['cohort_size'],
            'returned_count' => (int) $row['returned_count'],
            'computed_at'    => (string) $row['computed_at'],
            'created_at'     => (string) $row['created_at'],
            'updated_at'     => (string) $row['updated_at'],
        ];
    }

    private function cohortSize(string $date): int
    {
        if (!isset($this->cohortSizes[$date])) {
            $start = (int) strtotime($date . ' 00:00:00');
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query                    = $connection->newQuery();
            $this->cohortSizes[$date] = (int) $query->name('user')->where('user_reg_time', 'between', [$start, $start + 86399])->count();
        }

        return $this->cohortSizes[$date];
    }
}
