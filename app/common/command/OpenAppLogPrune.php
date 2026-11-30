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
 * `php think open-app-log:prune [--days=N]`（阶段 15「API 平台」计划任务包
 * 15A「应用凭据」）：清理 `open_app_log` 表里超过保留天数（按 `created_at`
 * 判定）的行——迁移文件
 * `20260920000102_create_open_app_log_table.php`「分区 vs 定期归档」一节
 * 的定期归档策略在这里落地，写法照抄 `NotifyPrune`。
 *
 * `--days` 未显式传时取 `config.open_app.log_retain_days`（默认 90，
 * `0`＝不清理）。
 *
 * 本命令只交付命令本身，尚未接入 `docker/` 编排里的 scheduler 定时任务——
 * `ScheduleRegistry` 的 `open_app_log_prune` 项（每天 05:00）已登记手动/
 * 定时触发的统一入口，<部署服务器> scheduler 循环需要作者确认后手动加入
 * （`../deploy/` 在仓库外，本命令不负责真正把它接进那个循环）。
 */
final class OpenAppLogPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('open-app-log:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理，0 表示不清理（0-3650）')
            ->setDescription('清理 open_app_log 表里超过保留天数的历史调用流水');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');
        if ($daysOption === null) {
            /** @var ConfigService $configService */
            $configService = app(ConfigService::class);
            $days          = (int) $configService->get('open_app')['log_retain_days'];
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

        $deleted = Db::name('open_app_log')->where('created_at', '<', $threshold)->delete();

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的应用调用流水</info>', $deleted, $days));

        return 0;
    }
}
