<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\metric\MetricPruneService;
use app\common\service\monitor\MonitorSwitch;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think metric:prune [--days=N]`（阶段 17「监控与安全」计划任务包
 * 17B，取舍 3/8）：清理超过保留天数的 `metric_hour`（小时粒度指标
 * 聚合），避免无界增长。真正的边界校验在
 * `MetricPruneService::prune()`，本类只负责参数解析、调用与输出，写法
 * 照抄 `app\common\command\StatPrune`。
 *
 * `--days=0` 同 `StatPrune` 既定口径：不是"不清理"的哨兵值，是非法
 * 输入（取舍 8：保留期下限不可为 0）。`metric_day` 长期保留，不在本
 * 命令清理范围内（见 `MetricPruneService` 类文档）。
 *
 * **默认保留天数的来源**（阶段 18「部署编排」计划任务包 18S，前端缺口
 * #13「监控设置」）：未显式传 `--days` 时（`ScheduleRegistry` 的
 * `metric_prune` 定时项从不传参，见该类文档）改读
 * `config('monitor')['metric_retain_days']`，不再是写死的
 * `MetricPruneService::DEFAULT_DAYS` 常量——站长现在可以通过
 * `PUT /admin/config/monitor` 调整这个值。`MetricPruneService::
 * DEFAULT_DAYS`（90）仍然是 `ConfigService::SCOPES['monitor']
 * ['metric_retain_days']['default']` 的取值来源，两处保持同一个数字，
 * 站长从未改过时的实际行为与改动前完全一致。**显式传 `--days` 时优先级
 * 更高**，不读配置——命令行参数是调用方明确的一次性意图，不应被配置
 * 覆盖（同 v11 全仓"显式参数优先于配置默认值"的既定口径）。
 */
final class MetricPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('metric:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理小时粒度指标聚合表 metric_hour；'
                . '下限 %d、上限 %d（取舍 8：保留期下限不可为 0，0 本身是非法值，不表示"不清理"）；'
                . '不传则读 config.monitor.metric_retain_days（默认 %d）',
                MetricPruneService::MIN_DAYS,
                MetricPruneService::MAX_DAYS,
                MetricPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的小时粒度指标聚合（metric_hour）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = (int) app(ConfigService::class)->get('monitor')['metric_retain_days'];
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须用
            // `=== false` 严格判断——裸 `false` 参与后续算术会被当成 0，
            // 阈值退化成"当前时刻"，`DELETE WHERE bucket_start < 当前
            // 时刻` 会清空几乎整张表（`StatPrune`/`PaymentCallbackLogPrune`
            // 已踩过同一形态）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $result = app(MetricPruneService::class)->prune($days);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>已清理指标小时聚合（保留 %d 天）：metric_hour=%d</info>',
            $days,
            $result['metric_hour'],
        ));

        // ：分钟粒度指标按 `monitor.retain_min_days`（v10 每日清理同一轮里一起做）。
        $minuteDays = (int) app(ConfigService::class)->get('monitor')['retain_min_days'];
        $output->writeln(sprintf(
            '<info>已清理指标分钟粒度（保留 %d 天）：metric_minute=%d</info>',
            $minuteDays,
            app(MetricPruneService::class)->pruneMinutes($minuteDays),
        ));

        return 0;
    }
}
