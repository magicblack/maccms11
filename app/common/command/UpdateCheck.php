<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\update\UpdateAdminService;
use app\common\service\update\UpdateVerificationException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think update:check`：拉取并验签官方更新清单，写共享状态。
 *
 * scheduler 通过 `ScheduleRegistry` 的 `update_check` 项调用；无人打开后台也会执行。按协议 §8：
 * security 900 s、stable 21600 s（命令内部按 `update.channel` 判定并命中缓存跳过）；失败负缓存 600 s。
 * 只读网络与写更新状态，不安装、不执行制品。
 */
final class UpdateCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('update:check')
            ->setDescription('检查并验签官方安全更新（scheduler 用；只更新状态，不安装）')
            ->addOption('manual', null, Option::VALUE_NONE, '手动刷新（忽略缓存，受限流）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $manual = (bool) $input->getOption('manual');
        try {
            $status = (new UpdateAdminService())->check($manual, 0);
        } catch (UpdateVerificationException $exception) {
            $output->writeln('ERROR=' . $exception->errorCode);

            return 1;
        }
        $output->writeln('STATE=' . (string) ($status['state'] ?? 'unknown'));
        $output->writeln('LATEST=' . (string) ($status['latest_version'] ?? ''));
        $output->writeln('ERROR=' . (string) ($status['error'] ?? ''));

        return 0;
    }
}
