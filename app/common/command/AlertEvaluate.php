<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\alert\AlertEvaluateService;
use app\common\service\monitor\MonitorSwitch;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think alert:evaluate`（阶段 17C； 照 v10 `MonitorCron` 的 `alert` 阶段）：评估全部启用的 `metric` 告警规则，
 * `ScheduleRegistry` key `alert_evaluate`，每分钟一次。`analytics` 规则每小时一次，见 {@see AlertEvaluateAnalytics}（v10 `anomaly` 阶段）。
 *
 * 退出码恒为 0：单条规则跳过（样本不足、Valkey 不可用）或出错只影响它自己，计数体现在输出里（见 `AlertEvaluateService`）。
 * `monitor.enabled` 关闭时输出 `monitor disabled`、不评估。
 */
class AlertEvaluate extends Command
{
    protected function configure(): void
    {
        $this->setName('alert:evaluate')
            ->setDescription('评估全部已启用的 metric 告警规则（持续、静默、恢复照 v10）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $output->writeln(self::summary(app(AlertEvaluateService::class)->evaluateAll($this->source())));

        return 0;
    }

    /** 本命令评估的规则来源。 */
    protected function source(): string
    {
        return 'metric';
    }

    /** @param array{evaluated: int, skipped: int, errored: int, triggered: int, recovered: int, notified: int, suppressed: int} $result */
    private static function summary(array $result): string
    {
        return sprintf(
            '<info>告警评估完成：evaluated=%d skipped=%d errored=%d triggered=%d recovered=%d notified=%d suppressed=%d</info>',
            $result['evaluated'],
            $result['skipped'],
            $result['errored'],
            $result['triggered'],
            $result['recovered'],
            $result['notified'],
            $result['suppressed'],
        );
    }
}
