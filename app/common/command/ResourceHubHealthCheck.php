<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\ResourceHub\DispatchJob;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Queue;

/**
 * `php think resource-hub:health-check`（阶段 18N-A「资源站中心对齐 v10」
 * 计划 §2.3，18N-A 验收返工第 1 条）：投递一个
 * `app\common\job\ResourceHub\DispatchJob`（队列 `collect.health_check`），
 * 由 worker 在异步执行该任务时按正常缓存语义取云端目录（缓存有效直接用
 * 缓存，过期/为空才出站拉取，失败回退备份），筛出到期未检测的云端目录/
 * 自定义站点，逐条投递 `app\common\job\ResourceHub\CheckJob`。
 *
 * **本命令自身仍然不发起任何出站请求**（计划硬约束 5）：命令只做一次
 * `Queue::push()`，具体投递几个站点、要不要刷新目录，全部推迟到 worker
 * 执行 `DispatchJob` 时才发生，不会拖住 `schedule:tick` 的同步调度轮次。
 *
 * **返工背景**（DispatchJob 类文档有完整记录，这里只留指针）：首版实现
 * 由本命令直接读 `ResourceHubCatalogService::fetchSitesFromCacheOnly()`
 * （只读缓存/备份），全新安装/缓存为空时会让「每小时自动检测」永远检测
 * 不到任何云端站点，与硬约束 5 的本意（不要在同步调度里拖住整轮，而不是
 * 禁止刷新目录）不符，改为两段式投递。
 */
final class ResourceHubHealthCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('resource-hub:health-check')
            ->setDescription('投递一个资源站健康检测调度任务，由 worker 按缓存语义取目录后筛出到期站点逐条投递检测任务（命令自身不出站）');
    }

    protected function execute(Input $input, Output $output): int
    {
        Queue::push(DispatchJob::class, [], 'collect.health_check');

        $output->writeln('<info>已投递 1 个资源站健康检测调度任务（命令自身不出站，具体检测站点数由 worker 取到目录后决定）</info>');

        return 0;
    }
}
