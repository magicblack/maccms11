<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think notify:prune [--days=N]`（阶段 10「通知体系」计划任务包 10A）：
 * 清理 `notify` 表里超过保留天数（按 `created_at` 判定）的行，同时清理
 * 广播行对应的 `notify_read` 已读标记（否则变成指向不存在通知的孤儿行，
 * 污染未读数计算，见 `NotifyService::adminDelete()` 同一处理口径）。
 *
 * `--days` 未显式传时取 `config.notify.retain_days`（默认 90，`0`＝不清理，
 * 同 `chatroom.retain_days` 既定口径）。
 *
 * 本命令只交付命令本身，尚未接入 `docker/` 编排里的 scheduler 定时任务——
 * 建议以 `chatroom:clean`/`cj:history-prune` 同样的方式加入 <部署服务器> scheduler
 * 每日跑一次，需作者确认后由主会话处理（`../deploy/` 在仓库外）。
 */
final class NotifyPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('notify:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理，0 表示不清理（0-3650）')
            ->setDescription('清理 notify 表里超过保留天数的历史通知（含广播对应的 notify_read 已读标记）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');
        if ($daysOption === null) {
            /** @var ConfigService $configService */
            $configService = app(ConfigService::class);
            $days          = (int) $configService->get('notify')['retain_days'];
        } else {
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false || $filtered < 0 || $filtered > 3650) {
                $output->writeln('<error>--days 必须是 0-3650 之间的整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        if ($days === 0) {
            $output->writeln('<info>保留天数为 0，跳过清理</info>');

            return 0;
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $expiredBroadcastIds = Db::name('notify')
            ->where('user_id', 0)
            ->where('created_at', '<', $threshold)
            ->column('id');

        $deleted = Db::name('notify')->where('created_at', '<', $threshold)->delete();

        if ($expiredBroadcastIds !== []) {
            Db::name('notify_read')->whereIn('notify_id', $expiredBroadcastIds)->delete();
        }

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的通知</info>', $deleted, $days));

        return 0;
    }
}
