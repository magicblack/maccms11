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
 * `php think stat:rollup --granularity=hour|day [--at=]`（阶段 16「AI 与
 * 数据分析」计划任务包 16B，取舍 6）：把 `stat_session`/`stat_pv`/
 * `stat_event` 三张明细表预计算成 `stat_hour`/`stat_day` 聚合表。
 *
 * `--granularity` 是枚举白名单（`hour`/`day`），非法值/缺失一律拒绝
 * （退出码 1），不做"猜一个默认粒度"的兜底——两种粒度的语义/调用频率
 * 差异很大，静默兜底容易让调用方以为跑了另一种粒度。
 *
 * `--at` 可选：显式指定要（重新）计算的 bucket，用于补算历史数据或
 * 幂等验证；不传则计算"最近一个已完整结束"的小时/天（见
 * `StatRollupService` 类文档）。格式非法（`InvalidArgumentException`，
 * Service 层抛出）与 Service 层其它异常（`RuntimeException`）
 * 需要同时 catch，同 `StatPrune` 既有写法。
 */
final class StatRollup extends Command
{
    private const GRANULARITIES = ['hour', 'day'];

    protected function configure(): void
    {
        $this->setName('stat:rollup')
            ->addOption('granularity', null, Option::VALUE_REQUIRED, '聚合粒度，必须是 hour 或 day')
            ->addOption('at', null, Option::VALUE_OPTIONAL, '要（重新）计算的 bucket，hour 粒度形如 "2026-09-20 13:00"，day 粒度形如 "2026-09-20"；不传则计算最近一个已完整结束的小时/天')
            ->setDescription('把埋点明细预计算成小时/日聚合表（stat_hour/stat_day）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $granularity = $input->getOption('granularity');
        if (!in_array($granularity, self::GRANULARITIES, true)) {
            $output->writeln('<error>--granularity 必须是 hour 或 day</error>');

            return 1;
        }

        $at = $input->getOption('at');
        $at = $at === null || $at === '' ? null : (string) $at;

        try {
            $service = app(StatRollupService::class);
            $result  = $granularity === 'hour' ? $service->rollupHour($at) : $service->rollupDay($at);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $bucket = $granularity === 'hour' ? $result['bucket_start'] : $result['bucket_date'];
        $output->writeln(sprintf(
            '<info>已计算 %s 聚合（bucket=%s）：pv=%d uv=%d session=%d bounce=%d events=%d</info>',
            $granularity,
            $bucket,
            $result['pv_count'],
            $result['uv_count'],
            $result['session_count'],
            $result['bounce_session_count'],
            count($result['event_counts']),
        ));

        return 0;
    }
}
