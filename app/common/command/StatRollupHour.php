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
 * `php think stat:rollup-hour [--at=]`（阶段 16「AI 与数据分析」计划
 * 任务包 16B）：`stat:rollup --granularity=hour` 的零必填参数版本，专供
 * `ScheduleRegistry`/`RunJob` 调度调用。
 *
 * **为什么需要这个独立命令**（而不是直接把 `stat:rollup` 登记进
 * `ScheduleRegistry`）：`app\common\job\Schedule\RunJob::runCommand()`
 * 固定用 `new Input([])`（零参数）调用登记的命令，而 `stat:rollup` 的
 * `--granularity` 是计划原文要求的**必填枚举**（不接受静默默认粒度——
 * 见 `StatRollup` 类文档，静默默认会让调用方以为跑了另一种粒度）。
 * 二者矛盾，解法沿用本仓库既有先例 `BufferFlushAll` 包一层零参数
 * 命令供调度使用（`buffer_flush` 登记的是 `buffer:flush-all` 而不是
 * 需要 `name` 参数的 `buffer:flush`，见 `ScheduleRegistry` 类文档）。
 * `stat:rollup --granularity=hour` 仍然保留、可手工调用（补算历史/
 * 显式指定 `--at`），二者共用同一个 `StatRollupService::rollupHour()`。
 */
final class StatRollupHour extends Command
{
    protected function configure(): void
    {
        $this->setName('stat:rollup-hour')
            ->addOption('at', null, Option::VALUE_OPTIONAL, '要（重新）计算的小时 bucket，形如 "2026-09-20 13:00"；不传则计算最近一个已完整结束的小时')
            ->setDescription('计算最近一个已完整结束的小时粒度聚合（stat_hour），供 scheduler 调用');
    }

    protected function execute(Input $input, Output $output): int
    {
        $at = $input->getOption('at');
        $at = $at === null || $at === '' ? null : (string) $at;

        try {
            $result = app(StatRollupService::class)->rollupHour($at);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已计算 hour 聚合（bucket=%s）：pv=%d uv=%d session=%d bounce=%d events=%d</info>',
            $result['bucket_start'],
            $result['pv_count'],
            $result['uv_count'],
            $result['session_count'],
            $result['bounce_session_count'],
            count($result['event_counts']),
        ));

        return 0;
    }
}
