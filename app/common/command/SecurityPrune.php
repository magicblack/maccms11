<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\monitor\MonitorSwitch;
use app\common\service\security\SecurityPruneService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think security:prune [--days=N]`（阶段 17「监控与安全」计划任务包
 * 17D，取舍 8）：清理超过保留天数的异常检测事件（`access_anomaly`）与
 * 已失效的 IP 封禁记录（`ip_block`，仍生效中的封禁不受影响）。真正的
 * 边界校验在 `SecurityPruneService::prune()`，本类只负责参数解析、调用
 * 与输出，写法照抄 `app\common\command\MetricPrune`。
 *
 * `--days=0` 同既有 `xxx:prune` 命令口径：非法输入，不是"不清理"的
 * 哨兵值（取舍 8：保留期下限不可为 0）。
 */
final class SecurityPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('security:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理 access_anomaly 全部行、ip_block 中已失效的行；'
                . '下限 %d、上限 %d（取舍 8：保留期下限不可为 0）；默认 %d（不传时 access_anomaly 改按 config.security.anomaly_retain_days）',
                SecurityPruneService::MIN_DAYS,
                SecurityPruneService::MAX_DAYS,
                SecurityPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的异常检测事件与已失效的 IP 封禁记录（access_anomaly/ip_block）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $daysOption = $input->getOption('days');

        $anomalyDays = null;
        if ($daysOption === null) {
            $days = SecurityPruneService::DEFAULT_DAYS;
            // ：没传 --days 时异常记录按 v10 `retain_access_days` 的对应键清理，ip_block 仍按默认 90 天。
            $anomalyDays = (int) (app(ConfigService::class)->get('security')['anomaly_retain_days'] ?? 30);
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须
            // `=== false` 严格判断，否则裸 `false` 参与算术被当成 0，
            // 阈值退化成"当前时刻"，会清空几乎整张表（同
            // `MetricPrune`/`StatPrune` 既有教训）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $result = app(SecurityPruneService::class)->prune($days, $anomalyDays);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已清理：access_anomaly=%d monitor_abnormal_access=%d（保留 %d 天）ip_block=%d（保留 %d 天）</info>',
            $result['access_anomaly'],
            $result['monitor_abnormal_access'],
            $anomalyDays === null ? $days : min(365, max(1, $anomalyDays)),
            $result['ip_block'],
            $days,
        ));

        return 0;
    }
}
