<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\plugin\kanjutheme\WatchCalendarService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/** `php think kanju:watch-calendar-build`：写入追剧日历周快照（Valkey 互斥）。 */
final class KanjuWatchCalendarBuild extends Command
{
    protected function configure(): void
    {
        $this->setName('kanju:watch-calendar-build')
            ->setDescription('生成 kanjutheme 追剧日历周快照')
            ->addOption('week', null, Option::VALUE_OPTIONAL, '周一日期 YYYY-MM-DD，默认本周');
    }

    protected function execute(Input $input, Output $output): int
    {
        $weekOpt = trim((string) $input->getOption('week'));
        $week    = $weekOpt !== '' ? $weekOpt : null;
        $result  = app(WatchCalendarService::class)->buildWeek($week);

        if ($result['skipped']) {
            $output->writeln('<comment>kanjutheme 插件未启用，跳过</comment>');

            return 0;
        }
        if (!$result['locked']) {
            $output->writeln('<comment>已有构建任务在跑，本次跳过</comment>');

            return 0;
        }

        $output->writeln(sprintf(
            '<info>追剧日历：%d 批次，%d 条</info>',
            $result['batches'],
            $result['rows'],
        ));

        return 0;
    }
}
