<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\metric\MetricRollupService;
use app\common\service\metric\MetricsUnavailableException;
use app\common\service\monitor\MonitorSwitch;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;

/**
 * `php think metric:rollup [--at=]`（阶段 17「监控与安全」计划任务包
 * 17B）：把 `MetricsService` 写进 Valkey 的分钟桶依次汇总成
 * `metric_hour`（小时）、`metric_day`（日）——计划原文「命令
 * `metric:rollup`（分钟→小时→日）」的两段在本命令里顺序各跑一次，
 * 不拆成两个命令：`rollupDay()` 依赖当天 `metric_hour` 已经写好，两步
 * 必须同一次调用内保证先后顺序，拆开会把"顺序依赖"这个约束转嫁给
 * scheduler 配置（容易配错）。
 *
 * 零必填参数，可直接被 `ScheduleRegistry`/`RunJob` 调度调用（`RunJob`
 * 固定用零参数 `Input` 调用），同时保留 `--at` 供手工补算历史数据/
 * 幂等验证——不需要像 `stat:rollup` 那样另包一个零参数版本，因为本命令
 * 从一开始就没有必填参数。
 *
 * **Valkey 不可达时干净退出，不崩溃**（独立审核第二轮返工必修项：审核
 * 实测断网后本命令曾经因未捕获的 `MetricsUnavailableException`（当时
 * 是裸 `RedisException`）崩溃退出，退出码由 PHP 致命错误决定，不受
 * 控）。现在显式 `catch`，记一条 `Log::error()`（本命令多数情况下由
 * scheduler 静默调度，没有人盯着控制台输出，不落日志等于没发生过）并
 * 返回退出码 1，与下面 `--at` 格式非法的既有退出码一致——都是"这次没
 * 算成功"，调用方（scheduler/运维监控）按非 0 退出码统一处理即可，不
 * 需要靠退出码区分两种失败原因，日志内容已经说明了原因。
 */
final class MetricRollup extends Command
{
    protected function configure(): void
    {
        $this->setName('metric:rollup')
            ->addOption('at', null, Option::VALUE_OPTIONAL, '要（重新）计算的小时 bucket，形如 "2026-09-20 13:00"；不传则计算最近一个已完整结束的小时（对应的日 bucket 一并重算）')
            ->setDescription('把指标分钟桶依次预计算成小时/日聚合表（metric_hour/metric_day）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $at = $input->getOption('at');
        $at = $at === null || $at === '' ? null : (string) $at;

        $service = app(MetricRollupService::class);

        try {
            $hourResult = $service->rollupHour($at);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        } catch (MetricsUnavailableException $e) {
            Log::error('metric:rollup 因 Valkey 不可达中止：' . $e->getMessage());
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        // 日 bucket 由刚算出的小时 bucket 推导（同一天），不是原样传
        // `$at`——`$at` 是 hour 粒度格式（"Y-m-d H:i"），`rollupDay()`
        // 需要的是 day 粒度格式（"Y-m-d"）。
        $dayAt     = substr($hourResult['bucket_start'], 0, 10) . ' 00:00';
        $dayResult = $service->rollupDay($dayAt);

        $output->writeln(sprintf(
            '<info>已计算指标聚合：hour bucket=%s（%d 组），day bucket=%s（%d 组）</info>',
            $hourResult['bucket_start'],
            $hourResult['groups'],
            $dayResult['bucket_date'],
            $dayResult['groups'],
        ));

        return 0;
    }
}
