<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\dashboard\DashboardSummaryService;
use app\common\service\dashboard\DashboardTrendsService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think dashboard:refresh`（阶段 12「后台管理全集」计划任务包 12B，
 * 取舍 6）：重新计算仪表板全部指标并整体覆盖写 Valkey 缓存，供
 * `GET /admin/dashboard/summary` 只读消费。已登记进
 * `app\common\service\schedule\ScheduleRegistry`（key `dashboard_refresh`），
 * 不需要额外的 CLI 手动触发路径——后台「定时任务管理」（12F）本身就提供
 * 手动触发入口。
 *
 * 不抛出未捕获异常：`DashboardSummaryService::refresh()` 内部已经把 Meili/
 * 对象存储两个外部依赖的失败各自吞掉并降级（设计要求 C），趋势部分
 * （`DashboardTrendsService::refresh()`，）对六个趋势块各自
 * try/catch 隔离降级，本命令唯一可能抛出的是数据库连接失败这类会影响
 * 全部统计的场景——这种情况下本次刷新整体失败是正确行为（写入一份
 * "部分字段来自故障状态"的快照反而更危险），命令按非 0 退出码退出，
 * 交给 `RunJob`/scheduler 的既有失败处理路径（`schedule_run.status=failed`
 * /输出记录异常信息）。
 *
 * 趋势快照与 summary 快照由**同一个命令**在同一次执行内写（：
 * 不新增定时任务，`ScheduleRegistry` 条目数与 `schedule_lock` 不变）；
 * 趋势部分排在 summary 之后：两部分的统计都依赖 MySQL，库不可用时整体
 * 失败一致，而趋势内部各块的失败不会影响 summary 快照已经写入的结果。
 */
final class DashboardRefresh extends Command
{
    protected function configure(): void
    {
        $this->setName('dashboard:refresh')
            ->setDescription('重新计算仪表板聚合数据并写入 Valkey 缓存');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var DashboardSummaryService $service */
        $service = app(DashboardSummaryService::class);

        $data = $service->refresh();

        /** @var DashboardTrendsService $trendsService */
        $trendsService = app(DashboardTrendsService::class);
        $trendsService->refresh();

        $output->writeln(sprintf(
            '<info>仪表板数据已刷新：generated_at=%s</info>',
            (string) $data['generated_at'],
        ));

        return 0;
    }
}
