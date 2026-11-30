<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\UserExpireVipService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think user:expire-vip`（阶段 7「用户与账号」计划任务包 7A，v11
 * 取舍 1：定时清理 `user_group_map` 里已过期的付费组映射，幂等，由
 * scheduler 角色调度）。
 */
final class UserExpireVip extends Command
{
    protected function configure(): void
    {
        $this->setName('user:expire-vip')
            ->setDescription('清理已过期付费会员组的 user_group_map 映射行（幂等，权限判定不依赖本命令）');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var UserExpireVipService $service */
        $service = app(UserExpireVipService::class);
        $count   = $service->run();

        $output->writeln(sprintf('<info>已清理 %d 条过期映射</info>', $count));

        return 0;
    }
}
