<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\alert\AlertPruneService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think alert:prune [--days=N]`（阶段 17「监控与安全」计划任务包
 * 17C，取舍 8：「保留期下限不可为 0」）：清理超过保留天数的
 * `alert_event`。真正的边界校验在 `AlertPruneService::prune()`，本类只
 * 负责参数解析、调用与输出，写法照抄 `app\common\command\MetricPrune`。
 *
 * `--days=0` 同既定口径：不是"不清理"的哨兵值，是非法输入。
 */
final class AlertPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('alert:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理告警事件表 alert_event；'
                . '下限 %d、上限 %d（取舍 8：保留期下限不可为 0，0 本身是非法值，不表示"不清理"）；默认 %d',
                AlertPruneService::MIN_DAYS,
                AlertPruneService::MAX_DAYS,
                AlertPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的告警事件（alert_event）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = AlertPruneService::DEFAULT_DAYS;
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须用
            // `=== false` 严格判断——裸 `false` 参与后续算术会被当成 0，
            // 阈值退化成"当前时刻"，`DELETE WHERE created_at < 当前时刻`
            // 会清空几乎整张表（同 `MetricPrune`/`StatPrune` 既定教训）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $result = app(AlertPruneService::class)->prune($days);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已清理告警事件（保留 %d 天）：alert_event=%d</info>',
            $days,
            $result['alert_event'],
        ));

        return 0;
    }
}
