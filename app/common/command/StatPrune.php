<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\analytics\StatPruneService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think stat:prune [--days=N]`（阶段 16「AI 与数据分析」计划任务包
 * 16A，取舍 7）：清理超过保留天数的埋点明细三张表
 * （`stat_session`/`stat_pv`/`stat_event`），避免无界增长。真正的边界
 * 校验在 `StatPruneService::prune()`（Service 层），本类只负责参数解析、
 * 调用与输出，`catch (RuntimeException | InvalidArgumentException)`
 * 同时兜住两种异常来源——`filter_var()` 解析失败走本类自己的分支（见
 * 下方注释），`StatPruneService` 抛的越界异常是 `InvalidArgumentException`，
 * 只 catch `RuntimeException` 会让越界输入变成未捕获异常。
 *
 * **`--days=0` 不是"不清理"**（与 `OpenAppLogPrune`/`PaymentCallbackLogPrune`
 * 等既有 prune 命令刻意不同，见 `StatPruneService` 类文档）：本类清理的是
 * 取舍 7 点名的"原始明细"，保留期下限不可为 0，因此 `--days=0` 与负数、
 * 超上界同一处理方式——一律拒绝，返回非 0 退出码，不删除任何行。
 */
final class StatPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('stat:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理三张埋点明细表（stat_session/stat_pv/stat_event）；'
                . '下限 %d、上限 %d（取舍 7：保留期下限不可为 0，0 本身是非法值，不表示"不清理"）；默认 %d',
                StatPruneService::MIN_DAYS,
                StatPruneService::MAX_DAYS,
                StatPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的埋点明细（stat_session/stat_pv/stat_event）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = StatPruneService::DEFAULT_DAYS;
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须用
            // `=== false` 严格判断——PHP 会把裸的 `false` 当 0 参与后续的
            // `time() - $days * 86400`，阈值退化成"当前时刻"，
            // `DELETE WHERE created_at < 当前时刻` 会清空几乎整张表
            // （15E `PaymentCallbackLogPrune` 已踩过同一形态）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $result = app(StatPruneService::class)->prune($days);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已清理埋点明细（保留 %d 天）：stat_session=%d stat_pv=%d stat_event=%d</info>',
            $days,
            $result['stat_session'],
            $result['stat_pv'],
            $result['stat_event'],
        ));

        return 0;
    }
}
