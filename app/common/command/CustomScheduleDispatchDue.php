<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\CustomSchedule\RunJob;
use app\common\service\schedule\CustomScheduleNextRunCalculator;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Queue;

/**
 * `php think custom-schedule:dispatch-due`（阶段 19「自定义定时任务」设计
 * 文档第 4/6 节）：scheduler 角色定期调用（登记进 `ScheduleRegistry` 作为
 * 一条 `every_cycle`，60 秒一轮，随 `schedule:tick` 自动执行）。
 *
 * 本命令不做业务判断，只做两件事：
 *
 * 1. 扫 `custom_schedule_task` 里 `status=1 AND next_run_at<=now()` 的行
 *    （一次最多 `--limit` 条，默认与 `CollectDispatchDue::
 *    MAX_DISPATCH_BATCH` 对齐），对每一行做乐观条件更新"认领"——
 *    `WHERE id=? AND next_run_at=<读到的原始值>`，未生效说明已被另一次
 *    并发扫描/立即执行请求抢先认领，跳过不投递。写法与
 *    `CollectDispatchDue::dispatchDueSyncJobs()` 处理 `ext_sync_job`
 *    逐字同构，不是新发明的并发模型（设计文档第 6 节）。
 * 2. 认领成功时同时把 `next_run_at` 按 `schedule_type` 重新算出并写入
 *    （`CustomScheduleNextRunCalculator::next()`），并投递队列
 *    `custom_schedule.run`（payload 只带 `{task_id}`）。
 *
 * {@see self::dispatchDue()} 是本命令与 `api.php/timming` 旧入口兼容层
 * （阶段 19L 计划批次三，`app\common\service\schedule\LegacyTimmingService`）
 * 共用的可编程调用入口——命令的 `execute()` 与旧入口分别是两条独立的
 * 触发路径，但都要落到同一条"扫描到期任务→乐观认领→投递"逻辑，这样
 * 两条路径同时触发时天然靠同一把乐观锁互斥，不会重复执行（见
 * `LegacyTimmingService` 类文档「并发」一节）。
 */
final class CustomScheduleDispatchDue extends Command
{
    /** 单次命令最多扫描/投递的到期自定义任务数，避免一次扫描锁太多行。 */
    private const MAX_DISPATCH_BATCH = 200;

    protected function configure(): void
    {
        $this->setName('custom-schedule:dispatch-due')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多投递的到期自定义任务数量（1-1000）', (string) self::MAX_DISPATCH_BATCH)
            ->setDescription('投递到期的站长自定义定时任务');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $output->writeln('<error>--limit 必须是 1-1000 之间的整数</error>');

            return 1;
        }

        $results    = $this->dispatchDue($limit);
        $dispatched = count(array_filter($results, static fn (array $r): bool => $r['dispatched']));

        $output->writeln(sprintf('<info>已投递 %d 个到期的自定义定时任务</info>', $dispatched));

        return 0;
    }

    /**
     * 扫描到期任务并逐一尝试乐观认领+投递，供命令本身与
     * `LegacyTimmingService` 共用（类文档已说明）。
     *
     * @return list<array{id: int, name: string, dispatched: bool, next_run_at: string, last_run_at: ?string}>
     */
    public function dispatchDue(int $limit, ?string $name = null): array
    {
        $now = date('Y-m-d H:i:s');

        $query = Db::name('custom_schedule_task')
            ->where('status', 1)
            ->where('next_run_at', '<=', $now);

        if ($name !== null) {
            $query->where('name', $name);
        }

        $rows = $query->order('id', 'asc')->limit($limit)->select()->toArray();

        $results = [];
        foreach ($rows as $row) {
            $dispatched = $this->claimAndDispatch($row, $now);
            $results[]  = [
                'id'          => (int) $row['id'],
                'name'        => (string) $row['name'],
                'dispatched'  => $dispatched,
                'next_run_at' => (string) $row['next_run_at'],
                'last_run_at' => $row['last_run_at'] !== null ? (string) $row['last_run_at'] : null,
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function claimAndDispatch(array $row, string $now): bool
    {
        $nextRunAt = CustomScheduleNextRunCalculator::next($row, (int) strtotime($now));

        // 条件更新：WHERE 带上读到的原始 next_run_at，未生效说明这一行
        // 已经被另一次并发扫描（或同一时刻的「立即执行」请求）抢先认领，
        // 跳过不投递——保证同一条到期任务同一时刻只会被投递一次。
        $affected = Db::name('custom_schedule_task')
            ->where('id', $row['id'])
            ->where('next_run_at', $row['next_run_at'])
            ->update([
                'next_run_at' => $nextRunAt,
                'last_run_at' => $now,
                'updated_at'  => $now,
                // ：任何认领都推进 `claim_seq`（本条件 `next_run_at <= now` 与新值必然不同，本身不受
                // 同秒 0 行问题影响，推进只是让它成为「任何认领都会推进」的真版本，见 `runNow()`）。
                'claim_seq' => Db::raw('claim_seq + 1'),
            ]);

        if ($affected > 0) {
            Queue::push(RunJob::class, ['task_id' => (int) $row['id']], 'custom_schedule.run');

            return true;
        }

        return false;
    }
}
