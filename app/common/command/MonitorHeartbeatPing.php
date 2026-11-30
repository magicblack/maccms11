<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\monitor\MonitorHeartbeatPinger;
use app\common\service\monitor\MonitorSwitch;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think monitor:heartbeat-ping`：向 `monitor.heartbeat_url` 发一次外部心跳，见 {@see MonitorHeartbeatPinger}。
 * `ScheduleRegistry` 键 `monitor_heartbeat_ping`，每轮执行。未配置或成功退出码 0，失败退出码 1（调度记录里可见）。
 */
final class MonitorHeartbeatPing extends Command
{
    protected function configure(): void
    {
        $this->setName('monitor:heartbeat-ping')
            ->setDescription('向 monitor.heartbeat_url 发一次外部心跳（未配置时跳过）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $result = app(MonitorHeartbeatPinger::class)->ping();
        if ($result === null) {
            $output->writeln('monitor.heartbeat_url 未配置，跳过');

            return 0;
        }
        if (!$result) {
            $output->writeln('<error>外部心跳失败（详见日志）</error>');

            return 1;
        }
        $output->writeln('外部心跳已发送');

        return 0;
    }
}
