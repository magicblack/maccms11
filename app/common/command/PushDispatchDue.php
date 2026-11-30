<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\Notify\PushJob;
use app\common\service\ConfigService;
use app\common\service\webpush\PushReadiness;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Queue;

/**
 * `php think push:dispatch-due`（阶段 10「通知体系」计划任务包 10D，
 * scheduler 角色定期调用，同 `collect:dispatch-due` 的既有范式）：
 *
 * 1. 认领 `push_queue` 里 `status=0`（待推送）的批次：条件更新
 *    `WHERE id=? AND status=0` 置 `status=1`，只有生效（真的抢到了这一行）
 *    才投递首个 `notify.push` Job——同一分钟内连跑两次本命令，同一个待推送
 *    批次只会被投递一次。
 * 2. 看门狗：`status=1`（推送中）且 `updated_at` 早于
 *    `config.webpush.stuck_timeout_seconds` 的批次，判定为"卡死无进展"
 *    （通常是 worker 进程被杀，`PushJob` 既没有 `delete()` 也没有
 *    `release()`），条件更新复位回 `status=0`，下一轮扫描会重新认领投递。
 *
 * 本命令只交付命令本身，尚未接入 `docker/` 编排里的 scheduler 定时任务——
 * 建议以 `collect:dispatch-due`/`notify:prune` 同样的方式加入 <部署服务器>
 * scheduler 定期跑（`../deploy/` 在仓库外，需作者确认后由主会话处理）。
 *
 * `--batch`/`--max`（阶段 19「自定义定时任务」验收方补充决定）：对应 v10
 * `api/controller/Timming.php::pushbroadcast()` 的 `batch`（单批订阅数，
 * v11 落在每个 `PushJob` 的 `batch_size` 参数）/`max`（单次运行最多认领
 * 投递的批次数，v11 即本命令的 `MAX_DISPATCH_BATCH`）。两者均可选，
 * 缺省时分别取 `config.webpush.batch_size` 与
 * `self::MAX_DISPATCH_BATCH`——普通 scheduler 定期调用不传，行为与此前
 * 完全一致；只有需要临时改变这次运行节奏时才显式传。
 */
final class PushDispatchDue extends Command
{
    /** 单次命令最多认领投递的待推送批次数，避免一次扫描锁太多行。 */
    private const MAX_DISPATCH_BATCH = 200;

    /** `--batch`/`--max` 显式传参时的合法范围，与 `config.webpush.batch_size` 的 min/max 一致。 */
    private const MIN_OVERRIDE = 1;
    private const MAX_OVERRIDE = 1000;

    protected function configure(): void
    {
        $this->setName('push:dispatch-due')
            ->addOption('batch', null, Option::VALUE_OPTIONAL, '覆盖单批订阅数（默认 config.webpush.batch_size，1-1000）')
            ->addOption('max', null, Option::VALUE_OPTIONAL, '覆盖单次最多认领投递的批次数（默认 200，1-1000）')
            ->setDescription('投递 status=0 的 Web Push 批次，并复位卡死超时的 status=1 批次');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);
        $cfg           = $configService->get('webpush');
        $batchSize     = (int) $cfg['batch_size'];
        $maxDispatch   = self::MAX_DISPATCH_BATCH;

        if ($input->getOption('batch') !== null) {
            $override = filter_var($input->getOption('batch'), FILTER_VALIDATE_INT);
            if ($override === false || $override < self::MIN_OVERRIDE || $override > self::MAX_OVERRIDE) {
                $output->writeln(sprintf('<error>--batch 必须是 %d-%d 之间的整数</error>', self::MIN_OVERRIDE, self::MAX_OVERRIDE));

                return 1;
            }
            $batchSize = $override;
        }

        if ($input->getOption('max') !== null) {
            $override = filter_var($input->getOption('max'), FILTER_VALIDATE_INT);
            if ($override === false || $override < self::MIN_OVERRIDE || $override > self::MAX_OVERRIDE) {
                $output->writeln(sprintf('<error>--max 必须是 %d-%d 之间的整数</error>', self::MIN_OVERRIDE, self::MAX_OVERRIDE));

                return 1;
            }
            $maxDispatch = $override;
        }

        // ：推送未就绪（总开关关闭或无公钥）时不派发，批次留在队列里，照 v10 `PushDispatcher::runQueue()` 的 `push_not_ready`。
        if (!PushReadiness::isReady($cfg)) {
            $output->writeln('<info>推送未启用（webpush.enabled 关闭或未配置公钥），本次不派发</info>');

            return 0;
        }

        $dispatched = $this->dispatchPendingQueues($batchSize, $maxDispatch);
        $resetCount = $this->resetStuckQueues((int) $cfg['stuck_timeout_seconds']);

        $output->writeln(sprintf('<info>已投递 %d 个待推送的 Web Push 批次</info>', $dispatched));
        $output->writeln(sprintf('<info>看门狗已复位 %d 个卡死超时的批次</info>', $resetCount));

        return 0;
    }

    private function dispatchPendingQueues(int $batchSize, int $maxDispatch): int
    {
        $rows = Db::name('push_queue')
            ->where('status', 0)
            ->order('id', 'asc')
            ->limit($maxDispatch)
            ->field(['id'])
            ->select()
            ->toArray();

        $now        = date('Y-m-d H:i:s');
        $dispatched = 0;

        foreach ($rows as $row) {
            $id = (int) $row['id'];

            // 条件更新：只有还是 status=0 才会生效，保证同一批次同一时刻
            // 只会被一次命令调用认领投递。
            $affected = Db::name('push_queue')->where(['id' => $id, 'status' => 0])->update([
                'status'     => 1,
                'updated_at' => $now,
            ]);

            if ($affected > 0) {
                Queue::push(PushJob::class, ['queue_id' => $id, 'batch_size' => $batchSize], 'notify.push');
                ++$dispatched;
            }
        }

        return $dispatched;
    }

    private function resetStuckQueues(int $timeoutSeconds): int
    {
        $threshold = date('Y-m-d H:i:s', time() - $timeoutSeconds);

        return Db::name('push_queue')
            ->where('status', 1)
            ->where('updated_at', '<', $threshold)
            ->update([
                'status'     => 0,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }
}
