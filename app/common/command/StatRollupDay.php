<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\analytics\StatRollupService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think stat:rollup-day [--at=]`（阶段 16「AI 与数据分析」计划
 * 任务包 16B）：`stat:rollup --granularity=day` 的零必填参数版本，专供
 * `ScheduleRegistry`/`RunJob` 调度调用。理由同 `StatRollupHour` 类文档。
 *
 * **调度时刻**：`ScheduleRegistry` 登记为 `daily_at 00:05`——必须早于
 * `stat_prune`（05:30）才能读到完整的前一天原始明细（取舍 7：明细有
 * 保留期，被 `stat:prune` 清理之后就聚合不出来了），选凌晨刚过 0 点
 * 是因为"昨天"这个 bucket 从 0 点起就已经完整结束，不需要等到接近
 * `05:30` 才跑，越早跑完风险窗口越小。
 */
final class StatRollupDay extends Command
{
    protected function configure(): void
    {
        $this->setName('stat:rollup-day')
            ->addOption('at', null, Option::VALUE_OPTIONAL, '要（重新）计算的日期 bucket，形如 "2026-09-20"；不传则计算昨天')
            ->setDescription('计算最近一个已完整结束的日粒度聚合（stat_day），供 scheduler 调用');
    }

    protected function execute(Input $input, Output $output): int
    {
        $at = $input->getOption('at');
        $at = $at === null || $at === '' ? null : (string) $at;

        try {
            $result = app(StatRollupService::class)->rollupDay($at);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已计算 day 聚合（bucket=%s）：pv=%d uv=%d session=%d bounce=%d events=%d</info>',
            $result['bucket_date'],
            $result['pv_count'],
            $result['uv_count'],
            $result['session_count'],
            $result['bounce_session_count'],
            count($result['event_counts']),
        ));

        return 0;
    }
}
