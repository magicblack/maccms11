<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\AccessLogPruneService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think access-log:prune [--days=N]`（阶段 17「监控与安全」计划
 * 任务包 17E，取舍 8）：清理超过保留天数的 `access_log` 行，避免这张
 * 抽样后仍然逐条追加的 PV 级日志表无界增长。真正的边界校验在
 * `AccessLogPruneService::prune()`（Service 层），本类只负责参数解析、
 * 调用与输出，写法照抄 `app\common\command\StatPrune`。
 *
 * 已登记进 `app\common\service\schedule\ScheduleRegistry`
 * （`access_log_prune`，每天 06:00）与 `config/console.php`——两处都要
 * 注册：`ScheduleRegistry` 只供编程式调用，`php think access-log:prune`
 * 走的是 `config/console.php`（本项目  记录过"只注册一处"的坑）。
 * `../deploy/docker-compose.yml` 在仓库外，只提建议不直接改，见交付报告。
 */
final class AccessLogPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('access-log:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理访问日志（access_log）；下限 %d、上限 %d'
                . '（取舍 8：保留期下限不可为 0，0 本身是非法值，不表示"不清理"）；默认 %d',
                AccessLogPruneService::MIN_DAYS,
                AccessLogPruneService::MAX_DAYS,
                AccessLogPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的访问日志（access_log）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = AccessLogPruneService::DEFAULT_DAYS;
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须用
            // `=== false` 严格判断——PHP 会把裸的 `false` 当 0 参与后续的
            // `time() - $days * 86400`，阈值退化成"当前时刻"，
            // `DELETE WHERE created_at < 当前时刻` 会清空几乎整张表
            // （同 `StatPrune` 类文档记录的先例）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $deleted = app(AccessLogPruneService::class)->prune($days);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的访问日志</info>', $deleted, $days));

        return 0;
    }
}
