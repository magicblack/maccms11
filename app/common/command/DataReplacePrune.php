<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\data\DataReplaceTaskService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think data-replace:prune [--days=N]`（阶段 12「后台管理全集」计划
 * 任务包 12E「批量数据操作」独立审核第一轮返工项 4）：清理超过保留期的
 * **已完结**（`done`/`failed`）批量替换任务及其原值快照
 * （`data_replace_task_row`）。`queued`/`running` 状态的任务一律不动——
 * 那些任务要么还没跑、要么正在跑，清理会破坏 `claim()` 三态裁决依赖的
 * 记录，也不存在"超过保留期"这个说法（保留期是按 `created_at` 判定的，
 * 未完结任务的生命周期还没结束）。
 *
 * 写法照抄 `NotifyPrune`：`--days` 未显式传时取默认值，`0`＝不清理。
 * 与 `NotifyPrune`/`ChatroomClean` 不同的是，本命令的默认保留天数
 * **不接入 `ConfigService`**（不新增站长可调的配置项）——本包新增代码
 * 已经足够多，这个默认值本身也不是站长需要频繁调整的东西，写死一个
 * 保守的常量已经能达到"避免无界增长"的目的，避免为一个清理周期的参数
 * 再往 `ConfigService` 那张已经很大的定义表里加一组键。
 *
 * **默认保留期取 365 天，刻意比 `notify.retain_days`（90）/
 * `chatroom.retain_days`（30）都更保守**：`data_replace_task_row` 里的
 * 原值记录是 v11 取舍 5「不做自动回滚」时唯一的人工回溯依据——一旦被
 * 清理，这个任务的替换动作就再也无法核对/手工改回了。保留期设短一点
 * 能省一点存储，但万一站长过了大半年才发现某次替换有问题需要回查，
 * 原值记录已经被删掉就彻底没有补救余地；相反保留期长一点，代价只是
 * 这张表多占一些磁盘（单任务最多 10000 行文本快照，对现代存储不是
 * 显著负担）。两者不对称，所以本命令的默认值故意比通知/聊天室这类
 * "过期了通常无所谓"的历史数据更保守。
 *
 * 尚未接入 `docker/`/`../deploy/` 的 scheduler 定时任务——已登记进
 * `app\common\service\schedule\ScheduleRegistry`（`data_replace_prune`，
 * 每天 04:30），需作者确认后在 <部署服务器> scheduler 循环里加一行，
 * `../deploy/` 在仓库外，不由本次改动直接改。
 */
final class DataReplacePrune extends Command
{
    private const DEFAULT_DAYS = 365;

    protected function configure(): void
    {
        $this->setName('data-replace:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理，0 表示不清理（0-3650，默认 ' . self::DEFAULT_DAYS . '）')
            ->setDescription('清理超过保留天数的已完结（done/failed）批量数据替换任务及其原值快照（queued/running 不动）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');
        if ($daysOption === null) {
            $days = self::DEFAULT_DAYS;
        } else {
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false || $filtered < 0 || $filtered > 3650) {
                $output->writeln('<error>--days 必须是 0-3650 之间的整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        if ($days === 0) {
            $output->writeln('<info>保留天数为 0，跳过清理</info>');

            return 0;
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $expiredIds = Db::name('data_replace_task')
            ->whereIn('status', [DataReplaceTaskService::STATUS_DONE, DataReplaceTaskService::STATUS_FAILED])
            ->where('created_at', '<', $threshold)
            ->column('id');

        if ($expiredIds === []) {
            $output->writeln('<info>没有超过保留期的已完结任务</info>');

            return 0;
        }

        // 两条 DELETE 必须在同一个事务里（12E 独立审核第二轮 P2）。
        // 删除顺序是先子表后父表，所以即便中断也只会留下「任务行还在、
        // 快照已删」的瞬时状态，不会产生阶段 8 孤儿 `ext_sync_job` 那种
        // 「子表有行、父表已经没了」的永久不一致；而且下次调度会用同一个
        // 查询条件把这批任务重新选中、自愈完成。包事务是把「瞬时不一致」
        // 也一并消掉，不是为了修一个已经存在的缺陷。
        $deleted = Db::transaction(static function () use ($expiredIds): int {
            Db::name('data_replace_task_row')->whereIn('task_id', $expiredIds)->delete();

            return Db::name('data_replace_task')->whereIn('id', $expiredIds)->delete();
        });

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的已完结批量替换任务（含原值快照）</info>', $deleted, $days));

        return 0;
    }
}
