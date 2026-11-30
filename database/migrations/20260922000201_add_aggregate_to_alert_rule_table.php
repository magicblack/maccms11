<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18 收尾任务包 18I（I2）：告警规则新增 `aggregate` 列，支持对
 * 耗时类直方图指标按“总和”而不仅是“观测次数”做阈值判断。
 *
 * 背景（`AlertRuleService`/`MetricsService::METRIC_QUEUE_JOB_DURATION`
 * 类文档、17C 返工 P1-3）：`MetricsService::sumRecentMinutes()` 对
 * `queue_job_duration` 这类直方图指标同时返回 `count`（观测次数）与
 * `sum`（耗时总和），但 `AlertEvaluateService::evaluateOne()` 之前只
 * 比较 `count`——选它做告警指标看起来是在监控耗时，实际只是在数任务
 * 发生了多少次，17C 返工把它从 `AlertRuleService::ALLOWED_METRICS`
 * 里整个排除掉止血。本迁移加回让站长显式选择比较口径的字段，
 * `queue_job_duration` 随之在 `AlertRuleService` 里重新放开（详见该
 * 类文档与 `EXCLUDED_METRICS` 注释）。
 *
 * `aggregate` ∈ {`count`, `sum`}，默认 `count`——**新增列必须带默认值
 * 且默认值等于改造前的隐含行为**，否则库里已有的规则（改造前只可能是
 * `count` 语义，且当时 `metric` 白名单根本不含 `queue_job_duration`）
 * 会因为多出一个 NULL 列而在下一次评估时行为不明确。默认 `count` 后，
 * 既有规则读到的 `aggregate` 恒为 `count`，`AlertEvaluateService` 的
 * 取值路径与改造前完全一致，行为零变化。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删列）。
 */
final class AddAggregateToAlertRuleTable extends Migrator
{
    public function change(): void
    {
        $this->table('alert_rule')
            ->addColumn('aggregate', 'string', [
                'limit'   => 8,
                'null'    => false,
                'default' => 'count',
                'after'   => 'metric',
                'comment' => '比较口径：count=观测次数（默认，改造前的隐含行为）/sum=耗时总和（仅 queue_job_duration 可用）',
            ])
            ->update();
    }
}
