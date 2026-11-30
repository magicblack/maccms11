<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\metric\MetricRollupService;
use app\common\service\metric\MetricsUnavailableException;
use app\common\service\monitor\MonitorSwitch;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think metric:flush-minute`：把最近 5 个已经结束的 Valkey 分钟桶
 * 写进 `metric_minute`（同一分钟重写覆盖，可重复执行）。scheduler 每轮执行；漏掉的分钟由每小时的 `metric:rollup` 补齐。
 * `monitor.enabled` 关闭时输出 `monitor disabled`、退出码 0、不读不写；Valkey 不可用时退出码 1。
 */
final class MetricFlushMinute extends Command
{
    protected function configure(): void
    {
        $this->setName('metric:flush-minute')
            ->setDescription('把最近已结束的指标分钟桶写入分钟粒度表（metric_minute）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        try {
            $result = app(MetricRollupService::class)->flushRecentMinutes();
        } catch (MetricsUnavailableException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>已写入指标分钟粒度：minutes=%d rows=%d</info>', $result['minutes'], $result['rows']));

        return 0;
    }
}
