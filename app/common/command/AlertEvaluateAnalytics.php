<?php

declare(strict_types=1);

namespace app\common\command;

/**
 * `php think alert:evaluate-analytics`：评估全部启用的
 * `analytics`（运营数据异常）告警规则。数据源本身是小时聚合，每小时跑一次（`ScheduleRegistry` key `alert_evaluate_analytics`）；
 * 每分钟跑只会为同一份数据反复拉 14 天基线。零参数命令（scheduler 只能零参数调度），其余同 {@see AlertEvaluate}。
 */
final class AlertEvaluateAnalytics extends AlertEvaluate
{
    protected function configure(): void
    {
        $this->setName('alert:evaluate-analytics')
            ->setDescription('评估全部已启用的运营数据异常（analytics）告警规则');
    }

    protected function source(): string
    {
        return 'analytics';
    }
}
