<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\Collect\HealthCheckJob;
use app\common\service\ConfigService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;
use think\facade\Queue;

/**
 * `php think collect:health-check`（阶段 18M「资源站健康检测」计划
 * §3.5）：按配置的间隔（`config.collect.health_check_interval_hours`，
 * 默认 1 小时，1-168 之间）筛出 `checked_at IS NULL OR checked_at <
 * now() - interval` 的资源站，逐个投递 `collect.health_check`
 * （`app\common\job\Collect\HealthCheckJob`）。
 *
 * **命令自身不发起任何出站请求**（计划硬约束 4）：真正的探测挪到队列由
 * worker 执行。scheduler 是 `schedule:tick` 同步执行的（本命令登记进
 * `app\common\service\schedule\ScheduleRegistry` 的
 * `collect_health_check` 项，`hourly_at` 第 25 分），命令本身如果串行
 * 对 N 个资源站发起外网请求，会把整轮 scheduler 调度拖住——同
 * `collect:dispatch-due`/`push:dispatch-due` 的既有写法（只投递、不执行）。
 *
 * **频率上限 vs 检测间隔是两件独立的事**（计划文档要求写清楚并测到）：
 * `ScheduleRegistry` 决定本命令多久跑一次（每小时一次，这是触发频率的
 * 上限），`health_check_interval_hours` 决定"距上次检测多久算过期、
 * 需要重新检测"——命令每次运行都会执行，但只会挑出 `checked_at` 已经
 * 超过配置间隔（或从未检测过）的资源站。举例：配置成 6 时，命令仍每小时
 * 触发一次，但每次扫描只会命中距上次检测已过 6 小时以上的行，不会让
 * 资源站每小时都被检测一次。这样不需要新增 `frequency` 类型，就能满足
 * "每小时或者每隔若干小时检测一次"的诉求。
 *
 * 查询按 `checked_at` 升序取行（`idx_collect_checked_at` 索引），MySQL
 * 对 `ORDER BY checked_at ASC` 把 `NULL` 排在最前——"从未检测过"的资源站
 * 天然排在"检测过但已过期"的资源站之前，实现计划要求的「最久未检测
 * 优先」。
 */
final class CollectHealthCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('collect:health-check')
            ->setDescription('按配置间隔筛出到期未检测的资源站，投递健康检测队列任务（自身不发起出站请求）');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);
        $intervalHours = (int) $configService->get('collect')['health_check_interval_hours'];

        $threshold = date('Y-m-d H:i:s', time() - $intervalHours * 3600);

        $ids = Db::name('collect')
            ->where(function ($query) use ($threshold): void {
                $query->whereNull('checked_at')->whereOr('checked_at', '<', $threshold);
            })
            ->order('checked_at', 'asc')
            ->column('id');

        foreach ($ids as $id) {
            Queue::push(HealthCheckJob::class, ['collect_id' => (int) $id], 'collect.health_check');
        }

        $output->writeln(sprintf('<info>已投递 %d 个到期未检测的资源站健康检测任务（间隔 %d 小时）</info>', count($ids), $intervalHours));

        return 0;
    }
}
