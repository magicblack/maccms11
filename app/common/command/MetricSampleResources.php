<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\monitor\MonitorSwitch;
use app\common\service\monitor\ResourceSampler;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think metric:sample-resources`：采**本节点**的 CPU/内存/磁盘并写入 Valkey 快照与历史
 * gauge 指标；抢到 `resource:leader:service` 的节点再采 MySQL 与 Valkey。
 *
 * **必须能在任意角色（web/queue/scheduler）的节点上独立运行、幂等**：`ScheduleRegistry` 只会在 scheduler 那一个节点执行
 * 注册的命令，没有「每节点各执行一次」的机制，所以部署要求 web、queue 各节点的容器也每分钟执行本命令
 * （见 `docs/contracts/admin-metrics.md`「部署清单」）；不在请求路径或队列事件里搭车采样。
 *
 * `monitor.resource_sample_enabled=false` 时输出一行说明、退出码 0，不写任何 Valkey 键。Valkey 不可用时退出码 1
 * （本节点快照没写进去），耗时不超过一次读超时。
 */
final class MetricSampleResources extends Command
{
    protected function configure(): void
    {
        $this->setName('metric:sample-resources')
            ->setDescription('采样本节点主机与容器资源写入 Valkey 快照与历史指标（MySQL/Valkey 由选主节点采）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $result = app(ResourceSampler::class)->run();

        if (!$result['enabled']) {
            $output->writeln('monitor.resource_sample_enabled 已关闭，跳过资源采样');

            return 0;
        }
        if (!$result['stored']) {
            $output->writeln('<error>Valkey 不可用，本节点资源快照未写入</error>');

            return 1;
        }
        $output->writeln(sprintf(
            '已采样 node=%s cpu=%s leader=%s',
            (string) $result['node'],
            $result['cpu_percent'] === null ? 'null' : (string) $result['cpu_percent'],
            $result['leader'] ? 'yes' : 'no',
        ));

        return 0;
    }
}
