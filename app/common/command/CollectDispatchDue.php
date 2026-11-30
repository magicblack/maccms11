<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\Ext\SyncJob;
use app\common\service\aichat\external\ExternalSourceRepository;
use app\common\service\collect\CollectRunService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Queue;

/**
 * `php think collect:dispatch-due`（阶段 8「采集与数据交换」计划任务包
 * 8E「外部数据源与资源中心 + 定时调度」，计划取舍 12、验收标准 10）：
 * scheduler 角色定期调用，做两件事：
 *
 * 1. 扫 `ext_sync_job` 里 `status=1 AND next_run_at<=now()` 的行，投递
 *    `ext.sync`（`app\common\job\Ext\SyncJob`），并把 `last_run_at`/
 *    `next_run_at` 推进。**投递前做条件更新**（`WHERE id=? AND
 *    next_run_at=<读到的原值>`），仿照 8B `CollectRunService::completePage()`
 *    的裁定——未生效（被另一次并发扫描抢先推进过）就跳过、不投递，保证
 *    同一分钟内连跑两次这个命令，同一条到期任务只会被投递一次。
 * 2. 看门狗（8B 遗留）：`collect_run` 里 `status=running` 且 `updated_at`
 *    早于 30 分钟前的行，判定为"卡死无进展"，直接置 `failed` 并写
 *    `last_error`——这类行通常是 `IngestJob`/`FetchJob` 所在的 worker 进程
 *    被杀、任务既没有 `delete()` 也没有 `release()` 导致 `collect_run`
 *    永远停在 `running`（`IngestJob` 本身的顶层异常兜底见该类文档，但
 *    兜底只覆盖"异常"这一种卡死原因，覆盖不了"进程被杀"）。
 *
 * 范围收窄（我已裁定，见 
 * 8E 任务描述）：`collect` 表目前没有定时字段（v10 `timming.php` 迁移列在
 * 阶段 17 范围外），本命令不处理 `collect` 的定时采集投递。
 */
final class CollectDispatchDue extends Command
{
    /** 看门狗判定阈值：running 状态超过这么多秒无进展即判定为卡死。 */
    private const WATCHDOG_TIMEOUT_SECONDS = 1800;

    /** 单次命令最多扫描/投递的到期同步任务数，避免一次扫描锁太多行。 */
    private const MAX_DISPATCH_BATCH = 200;

    protected function configure(): void
    {
        $this->setName('collect:dispatch-due')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多投递的到期 ext_sync_job 数量（1-1000）', (string) self::MAX_DISPATCH_BATCH)
            ->setDescription('投递到期的外部数据源同步任务，并清理卡死超时的采集运行记录');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $output->writeln('<error>--limit 必须是 1-1000 之间的整数</error>');

            return 1;
        }

        $dispatched = $this->dispatchDueSyncJobs($limit);
        $resetCount = $this->resetStuckCollectRuns();

        $output->writeln(sprintf('<info>已投递 %d 个到期的外部数据源同步任务</info>', $dispatched));
        $output->writeln(sprintf('<info>看门狗已重置 %d 条卡死超过 30 分钟的采集运行记录</info>', $resetCount));

        return 0;
    }

    private function dispatchDueSyncJobs(int $limit): int
    {
        $now = date('Y-m-d H:i:s');
        // 联合同步（AI 对话站外目录，/#369）的任务与 8E 共用这张表，但不走 SyncJob，这里不认领，由后台「同步」按钮的 ExternalSyncRunner 执行。
        $rows = Db::name('ext_sync_job')
            ->where('type', '<>', ExternalSourceRepository::FEDERATION_JOB_TYPE)
            ->where('status', 1)
            ->where('next_run_at', '<=', $now)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $dispatched = 0;
        foreach ($rows as $row) {
            if ($this->claimAndDispatch($row, $now)) {
                ++$dispatched;
            }
        }

        return $dispatched;
    }

    /**
     * 单行乐观认领+投递，从 {@see self::dispatchDueSyncJobs()} 拆出（阶段
     * 19V-4）——拆出的唯一目的是让测试能反射直调这一个方法、用共享的行
     * 快照 + 不同的 `$now` 精确命中乐观锁 WHERE 条件本身，同
     * `app\common\command\CustomScheduleDispatchDue::claimAndDispatch()`
     * 的既定做法（`tests/Feature/Legacy/LegacyTimmingHttpTest.php`「两次
     * 认领读到同一份旧快照」一条）。
     *
     * **拆出时顺带的一处微小改动**（如实记录，不是"逐字照抄"）：
     * `next_run_at` 的计算从原来的 `time() + interval_sec` 改成
     * `strtotime($now) + interval_sec`——与
     * `CustomScheduleDispatchDue::claimAndDispatch()` 的写法对齐，也是
     * 白盒测试成立的前提：测试要靠"传入不同的 `$now`"让两次认领算出不同
     * 的目标值，排除"写入值与当前值恰好相同导致 UPDATE 报 affected=0"
     * 这个混淆变量（见 `tests/fixtures/LegacyTimmingHttpWorker.php` 类文档
     * 同一陷阱的说明）；如果继续用 `time()`，两次反射调用几乎必然落在
     * 同一秒内，算出相同的 `$nextRunAt`，测试会失去意义。生产行为的实际
     * 差异可忽略不计：`$now` 本来就是 `dispatchDueSyncJobs()` 顶部读到的
     * "本轮扫描起始时刻"，与循环内逐行调用 `time()` 之间最多相差几毫秒
     * （单批最多 `--limit` 条，默认 200 行）。
     *
     * @param array<string, mixed> $row
     */
    private function claimAndDispatch(array $row, string $now): bool
    {
        $nextRunAt = date('Y-m-d H:i:s', strtotime($now) + (int) $row['interval_sec']);

        // 条件更新：WHERE 带上读到的原始 next_run_at，未生效说明这一行
        // 已经被另一次并发扫描（或同一分钟内连跑两次本命令）抢先推进过，
        // 跳过不投递——保证同一条到期任务同一时刻只会被投递一次。
        $affected = Db::name('ext_sync_job')
            ->where('id', $row['id'])
            ->where('next_run_at', $row['next_run_at'])
            ->update([
                'last_run_at' => $now,
                'next_run_at' => $nextRunAt,
                'updated_at'  => $now,
            ]);

        if ($affected > 0) {
            Queue::push(SyncJob::class, ['job_id' => (int) $row['id']], 'ext.sync');

            return true;
        }

        return false;
    }

    private function resetStuckCollectRuns(): int
    {
        $threshold = date('Y-m-d H:i:s', time() - self::WATCHDOG_TIMEOUT_SECONDS);

        return Db::name('collect_run')
            ->where('status', CollectRunService::STATUS_RUNNING)
            ->where('updated_at', '<', $threshold)
            ->update([
                'status'     => CollectRunService::STATUS_FAILED,
                'last_error' => '看门狗判定超时：运行记录超过 30 分钟无进展，自动置为失败，请使用「续采」恢复',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }
}
