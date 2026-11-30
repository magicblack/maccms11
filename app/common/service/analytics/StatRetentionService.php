<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use DateTime;
use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think stat:retention --days=N [--at=]` 的业务逻辑（阶段 16「AI 与
 * 数据分析」计划任务包 16B，取舍 9：「留存与漏斗按日批计算，不提供即席
 * 多维查询」）。数据源是 16A 交付的 `stat_session`，写入 `stat_retention`。
 *
 * **访客口径**：与 `stat_hour`/`stat_day` 的 UV 完全一致——按
 * `(ip_truncated, device_category)` 组合去重的近似值，不是精确的人
 * （取舍 8：`stat_session` 不落 uid，见
 * `docs/contracts/admin-analytics.md`「UV 与留存的口径」一节）。
 *
 * **一次运行计算哪些格子**：`$reference`（`--at`，不传则默认"昨天"——
 * 必须是已完整结束的一天，避免用不完整的当天数据）往前数 `1..$days`
 * 天，第 `i` 天记为 `cohort_date`；本次运行计算 `(cohort_date, i)` 这
 * 个格子——`cohort_date + i` 天恰好等于 `$reference`，保证"首访日"与
 * "回访日"两天都已经完整结束，不会因为当天数据不全而算出偏低的留存率。
 * `--days=N` 越大，一次运行往回追溯的首访日越多、覆盖的回访间隔越长。
 *
 * **幂等**：同一个 `(cohort_date, interval_days)` 格子的重复计算在
 * **同一事务内先 DELETE 该格子的既有行、再 INSERT 新计算结果**，理由
 * 同 `StatRollupService` 类文档「幂等」一节（不用条件更新，规避
 * affected-rows 陷阱）。`uk_cohort_interval` 唯一键是这个方案的基础。
 */
final class StatRetentionService
{
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 365;
    /** `stat_retention.cohort_type`：本类写首访访客留存。 */
    public const COHORT_TYPE = 'visitor';

    /**
     * @return array<int, array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int}>
     *
     * @throws InvalidArgumentException `$days` 越界或 `$at` 格式非法
     */
    public function computeBatch(int $days, ?string $at): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $reference = self::resolveReferenceDay($at);

        $results = [];
        for ($interval = 1; $interval <= $days; $interval++) {
            $results[] = $this->computeCell($reference, $interval);
        }

        return $results;
    }

    /**
     * 不用原生 SQL 自连接（理由同 `StatRollupService::computeMetrics()`
     * 类文档：`Db::query()` 会被 PHPStan 报 `staticMethod.notFound`，
     * 查询构造器就能表达清楚，没必要扩大 `phpstan.neon` 的忽略清单）。
     * 改用「分别查 cohort 日/回访日两个窗口内的去重访客集合 → PHP 里
     * 求交集」。
     *
     * @return array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int}
     */
    private function computeCell(string $reference, int $interval): array
    {
        $cohortDate = date('Y-m-d', (int) strtotime($reference . " -{$interval} days"));

        $cohortFrom = $cohortDate . ' 00:00:00';
        $cohortTo   = date('Y-m-d 00:00:00', (int) strtotime($cohortDate . ' +1 day'));
        $returnFrom = $reference . ' 00:00:00';
        $returnTo   = date('Y-m-d 00:00:00', (int) strtotime($reference . ' +1 day'));

        $cohortSet = self::distinctVisitorSet($cohortFrom, $cohortTo);
        $returnSet = self::distinctVisitorSet($returnFrom, $returnTo);

        $cohortSize    = count($cohortSet);
        $returnedCount = count(array_intersect_key($cohortSet, $returnSet));
        $now           = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            // ：同表另有日汇总写入的注册会员留存（`cohort_type='register'`），这里只覆盖首访访客格子
            Db::name('stat_retention')
                ->where('cohort_date', $cohortDate)
                ->where('cohort_type', self::COHORT_TYPE)
                ->where('interval_days', $interval)
                ->delete();
            Db::name('stat_retention')->insert([
                'cohort_date'    => $cohortDate,
                'cohort_type'    => self::COHORT_TYPE,
                'interval_days'  => $interval,
                'cohort_size'    => $cohortSize,
                'returned_count' => $returnedCount,
                'computed_at'    => $now,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();

            throw $e;
        }

        return [
            'cohort_date'    => $cohortDate,
            'interval_days'  => $interval,
            'cohort_size'    => $cohortSize,
            'returned_count' => $returnedCount,
        ];
    }

    /**
     * `[$from, $to)` 窗口内按 `(ip_truncated, device_category)` 去重的
     * 访客集合，以 `"ip|device" => true` 的关联数组形式返回，供调用方
     * 用 `array_intersect_key()` 求交集（`count()` 即该集合大小）。
     *
     * @return array<string, true>
     */
    private static function distinctVisitorSet(string $from, string $to): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('stat_session');
        /** @var array<int, array{ip_truncated: string, device_category: string}> $rows */
        $rows = $query
            ->where('started_at', '>=', $from)
            ->where('started_at', '<', $to)
            ->field(['ip_truncated', 'device_category'])
            ->group('ip_truncated, device_category')
            ->select()
            ->toArray();

        $set = [];
        foreach ($rows as $row) {
            $set[$row['ip_truncated'] . '|' . $row['device_category']] = true;
        }

        return $set;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resolveReferenceDay(?string $at): string
    {
        if ($at === null) {
            return date('Y-m-d', (int) strtotime('-1 day'));
        }

        $parsed = DateTime::createFromFormat('Y-m-d', $at);
        if ($parsed === false || $parsed->format('Y-m-d') !== $at) {
            throw new InvalidArgumentException('--at 格式非法，需要 "Y-m-d" 形如 2026-09-20');
        }

        return $at;
    }
}
