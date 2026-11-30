<?php

declare(strict_types=1);

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think cj:history-prune [--days=90]`（阶段 8「采集与数据交换」计划
 * 8D）：清理 `cj_history` 表里超过 `--days` 天的去重指纹行（按
 * `created_at` 判定），供 scheduler 角色定期调度——不清理的话这张表只增不减，
 * 长期运行会让"是否已采集过"这条 `md5` 主键查询越来越慢。清理已过期指纹
 * 不影响已经入库的 `vod`/`art`/`manga` 内容，只是让对应 URL 重新有机会被
 * 「取链接」再次收录。
 *
 * 本命令只交付命令本身，尚未接入 `docker/` 编排里的 scheduler 定时任务——
 * 需要作者确认后由主会话把它加进 scheduler 的命令列表（同 `docker/README.md`
 * 里其它 `php think` 定时命令的登记方式）。
 */
final class CjHistoryPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('cj:history-prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理（1-3650）', '90')
            ->setDescription('清理 cj_history 表里超过指定天数的去重指纹行');
    }

    protected function execute(Input $input, Output $output): int
    {
        $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT);
        if ($days === false || $days < 1 || $days > 3650) {
            $output->writeln('<error>--days 必须是 1-3650 之间的整数</error>');

            return 1;
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);
        $deleted   = Db::name('cj_history')->where('created_at', '<', $threshold)->delete();

        $output->writeln(sprintf('<info>已清理 %d 行超过 %d 天的采集去重指纹</info>', $deleted, $days));

        return 0;
    }
}
