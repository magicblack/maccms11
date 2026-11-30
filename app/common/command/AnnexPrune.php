<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\upload\AnnexService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think annex:prune [--days=N]`（阶段 13「系统设置与外部整合」计划
 * 任务包 13A「通用上传与附件台账」，v11 取舍 5）：清理未被引用
 * （`annex.mid` 为 `NULL`）且创建时间超过保留天数的孤儿附件，含对象存储
 * 侧的物理删除——不在请求内删（取舍 5），只在这个命令 + scheduler 定时
 * 触发（`app\common\service\schedule\ScheduleRegistry` 的 `annex_prune`
 * 项）里做。
 *
 * `--days` 未显式传时取 `config.upload.retain_days`（默认 30，`0`＝不清理，
 * 同 `chatroom.retain_days`/`notify.retain_days` 既定口径），写法照抄
 * `NotifyPrune`。
 */
final class AnnexPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('annex:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理，0 表示不清理（0-3650）')
            ->setDescription('清理未被引用且超过保留天数的孤儿附件（含对象存储侧物理删除）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');
        if ($daysOption === null) {
            /** @var ConfigService $configService */
            $configService = app(ConfigService::class);
            $days          = (int) $configService->get('upload')['retain_days'];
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

        /** @var AnnexService $annexService */
        $annexService = app(AnnexService::class);
        $pruned       = $annexService->prune($days);

        $output->writeln(sprintf('<info>已清理 %d 个超过 %d 天未被引用的孤儿附件</info>', $pruned, $days));

        return 0;
    }
}
