<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\UserProfileCalcService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think user:profile-calc`（阶段 7「用户与账号」计划任务包 7D「邀请
 * 关系与用户画像」，v11 取舍第 9 条：离线命令基于 `user_record` 重算
 * `user_profile`，不对前台暴露，只供后台查看；幂等，可重复执行）。
 */
final class UserProfileCalc extends Command
{
    protected function configure(): void
    {
        $this->setName('user:profile-calc')
            ->setDescription('基于 user_record 重算全部会员的 user_profile 画像（幂等，可重复执行）');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var UserProfileCalcService $service */
        $service   = app(UserProfileCalcService::class);
        $processed = $service->run();

        $output->writeln(sprintf('<info>已重算 %d 个会员的画像</info>', $processed));

        return 0;
    }
}
