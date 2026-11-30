<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\search\MeiliTaskMonitor;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think meili:check-tasks`（阶段 5D-2「查询接入与降级」计划，作者
 * 裁定并入本批：「异步任务级失败的可观测性」）：扫描 Meili 最近的任务，
 * 把新出现的 `failed` 任务记进日志。设计取舍见 `MeiliTaskMonitor` 类
 * docblock「定时轮询 vs 写入后异步核查」一节。
 *
 * 供部署环境的周期性调度调用（同 `search:cache-clear`/`buffer:flush` 的
 * 既有运维模式，建议频率：与索引写入频率相当，例如每分钟一次）——
 * 具体 crontab 配置在仓库外的 `../deploy/`，不属于本批次范围。
 *
 * 不抛出未捕获异常：`MeiliTaskMonitor::checkFailedTasks()` 已经把所有
 * 失败都内部 catch 掉，本命令永远返回 0（同 `meili:ping`「不得抛出未捕获
 * 异常」的既有约定，虽然本命令的失败路径已经不会走到这里）。
 */
final class MeiliTaskCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('meili:check-tasks')
            ->setDescription('扫描 Meili 最近任务，记录新出现的失败任务（任务级失败可观测性）');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var MeiliTaskMonitor $monitor */
        $monitor = app(MeiliTaskMonitor::class);

        $failedCount = $monitor->checkFailedTasks();

        $output->writeln(sprintf('<info>本次检查发现 %d 个新失败任务（已记入日志）</info>', $failedCount));

        return 0;
    }
}
