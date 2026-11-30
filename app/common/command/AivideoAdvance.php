<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\plugin\aivideo\AivideoTaskService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think aivideo:advance [--limit=N]`：推进 AI 短视频插件（`aivideo`）的生成任务，scheduler 每分钟一次。
 *
 * 替代 v10 `addons/mpt` 的三条推进路径：任务台 JS 每 5 秒轮询（L1）、`app_init` 响应后兜底（L2，用 `runtime/mpt/poll.lock` 本地锁文件，违反无状态）、
 * 宝塔计划任务调 cron URL（L3）。插件未启用时什么也不做、退出 0（scheduler 每轮都会调到它）。
 */
final class AivideoAdvance extends Command
{
    protected function configure(): void
    {
        $this->setName('aivideo:advance')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '本轮最多推进几条（1-20，缺省用插件设置的 poll_limit）', '0')
            ->setDescription('推进 AI 短视频插件的生成任务（查询进度、超时判失败、完成后下载成片）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 0 || $limit > 20) {
            $output->writeln('<error>--limit 必须是 0-20 之间的整数</error>');

            return 1;
        }
        if ((int) Db::name('plugin')->where('slug', 'aivideo')->value('status') !== 2) {
            $output->writeln('AI 短视频插件未启用，跳过');

            return 0;
        }

        $res = app(AivideoTaskService::class)->advance($limit);
        if (!$res['ok']) {
            $output->writeln('<error>' . $res['msg'] . '</error>');

            return 1;
        }
        $d = $res['data'];
        $output->writeln($d['busy'] === 1
            ? '另一个节点正在推进，跳过'
            : sprintf('检查 %d 条：完成 %d、失败 %d、未完成 %d、留到下一轮 %d', $d['checked'], $d['done'], $d['failed'], $d['pending'], $d['deferred']));

        return 0;
    }
}
