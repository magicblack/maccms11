<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\analytics\StatRetentionService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think stat:retention --days=N [--at=]`（阶段 16「AI 与数据分析」
 * 计划任务包 16B，取舍 9）：按日批计算留存表 `stat_retention`。业务逻辑
 * 全在 `StatRetentionService`，本类只做参数解析、调用与输出。
 *
 * `--days` 的三种非法输入（下界、上界、非数字）沿用与 `StatPrune` 相同
 * 的防线写法：`filter_var()` 解析失败必须 `=== false` 严格判断，不能
 * 用 `(int) $daysOption` 直接强转——非数字字符串强转成整数会静默得到
 * 0，若本类没有这道显式拒绝，将来 `StatRetentionService::MIN_DAYS` 的
 * 下界校验被改动/绕过时就完全没有第二道防线兜底。
 *
 * `catch (RuntimeException | InvalidArgumentException)` 同时兜住两种
 * 异常来源：`filter_var()` 解析失败走本类自己的分支，
 * `StatRetentionService` 抛的越界/`--at` 格式非法异常是
 * `InvalidArgumentException`。
 */
final class StatRetention extends Command
{
    protected function configure(): void
    {
        $this->setName('stat:retention')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '往回追溯的回访间隔天数（1..N 均计算一格），下限 %d、上限 %d；默认 %d',
                StatRetentionService::MIN_DAYS,
                StatRetentionService::MAX_DAYS,
                7,
            ))
            ->addOption('at', null, Option::VALUE_OPTIONAL, '参照日（回访日），形如 "2026-09-20"；不传则默认"昨天"（必须是已完整结束的一天）')
            ->setDescription('按日批计算留存表 stat_retention（首访日 x 回访间隔 x 访客数）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = 7;
        } else {
            // 防御性单行：见类文档，`filter_var()` 失败必须 `=== false` 严格判断。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        $at = $input->getOption('at');
        $at = $at === null || $at === '' ? null : (string) $at;

        try {
            $results = app(StatRetentionService::class)->computeBatch($days, $at);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>已计算 %d 个留存格子</info>', count($results)));
        foreach ($results as $cell) {
            $output->writeln(sprintf(
                '  cohort_date=%s interval_days=%d cohort_size=%d returned_count=%d',
                $cell['cohort_date'],
                $cell['interval_days'],
                $cell['cohort_size'],
                $cell['returned_count'],
            ));
        }

        return 0;
    }
}
