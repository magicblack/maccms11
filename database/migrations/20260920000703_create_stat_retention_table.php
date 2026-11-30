<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 留存表（阶段 16「AI 与数据分析」计划任务包 16B，取舍 9：「留存与漏斗
 * 按日批计算，不提供即席多维查询」）。由 `php think stat:retention
 * --days=N [--at=]` 写入，一行代表「首访日 × 回访间隔」这一个格子：
 * `cohort_date` 当天首次出现的访客里，有多少个在
 * `cohort_date + interval_days` 那一天又出现过。
 *
 * **「访客」口径与 `stat_hour`/`stat_day` 的 UV 完全一致**：按
 * `(ip_truncated, device_category)` 组合去重的近似值，不是真实用户
 * （16A 的 `stat_session` 按取舍 8 不落 uid，本表无法、也不应该做到
 * 精确的人）。同一网段/同一设备类别的不同真实访客会被合并计为一个
 * "访客"，这是取舍 8 隐私要求下的必然代价，见
 * `docs/contracts/admin-analytics.md`「UV 与留存的口径」一节。
 *
 * `cohort_size`：`cohort_date` 当天的访客数（分母）。
 * `returned_count`：其中在 `cohort_date + interval_days` 那天也出现过
 * 的访客数（分子）。留存率 = `returned_count` / `cohort_size`，同
 * `stat_hour`/`stat_day` 的跳出率一样**不落库存储**，由读端现算。
 *
 * **幂等**：`stat:retention` 对同一 `(cohort_date, interval_days)` 采用
 * 「同一事务内先删该行再插入」，`uk_cohort_interval` 唯一键是这个幂等
 * 设计的基础。
 *
 * 索引：`(cohort_date, interval_days)` 唯一（幂等基础；`cohort_date`
 * 是复合唯一键最左列，天然服务按首访日范围查询，不需要再加一个单列
 * 索引）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateStatRetentionTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_retention', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '留存表（阶段16B，由 stat:retention 预计算写入，按日批计算）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('cohort_date', 'date', ['null' => false, 'comment' => '首访日（cohort 归属日期）'])
            ->addColumn('interval_days', 'smallinteger', ['signed' => false, 'null' => false, 'comment' => '回访间隔天数（1 表示次日留存，7 表示第 7 天留存）'])
            ->addColumn('cohort_size', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '首访日当天的近似访客数（分母）'])
            ->addColumn('returned_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '首访日+interval_days 那天回访的近似访客数（分子）'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 stat:retention 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['cohort_date', 'interval_days'], ['name' => 'uk_cohort_interval', 'unique' => true])
            ->create();
    }
}
