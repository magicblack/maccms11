<?php

declare(strict_types=1);

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * `php think payment-callback-log:prune [--days=N]`（阶段 15「API 平台」
 * 计划任务包 15E）：清理超过保留天数的 `payment_callback_log` 行，避免
 * 该表无界增长（同 `buffer_flush_log`/`data_replace_task` 是同一类欠债，
 * 本次不重复欠）。写法照抄 `DataReplacePrune`：`--days` 未显式传时取
 * 默认值，`0`＝不清理，默认值不接入 `ConfigService`（同 `DataReplacePrune`
 * 的理由：不是站长需要频繁调整的参数，不为它再往配置表加一组键）。
 *
 * **默认保留期取 180 天**：比通用统计类日志的
 * `BufferFlushService::LOG_RETENTION_DAYS`（7 天）长得多——这张表是支付
 * 对账凭证（含验签失败、金额不符等拒绝记录），站长核账周期通常按季度/
 * 半年，短保留期会让"上个季度到底重试了几次"这类事后追查失去依据；但
 * 也不像 `DataReplacePrune` 的 365 天那么保守——回调流水不是"无法回滚的
 * 唯一依据"（`payment_order`/`points_log` 才是权威账本，回调流水只是
 * 辅助排障与对账信息），180 天是两者之间的折中。
 *
 * 尚未接入 `docker/`/`../deploy/` 的 scheduler 定时任务——已登记进
 * `app\common\service\schedule\ScheduleRegistry`（`payment_callback_log_prune`，
 * 每天 05:10），需作者确认后在 <部署服务器> scheduler 循环里加一行，
 * `../deploy/` 在仓库外，不由本次改动直接改。
 */
final class PaymentCallbackLogPrune extends Command
{
    private const DEFAULT_DAYS = 180;

    protected function configure(): void
    {
        $this->setName('payment-callback-log:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '保留天数，超过则清理，0 表示不清理（0-3650，默认 ' . self::DEFAULT_DAYS . '）')
            ->setDescription('清理超过保留天数的支付回调流水（payment_callback_log）');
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

        $deleted = Db::name('payment_callback_log')->where('created_at', '<', $threshold)->delete();

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的支付回调流水</info>', $deleted, $days));

        return 0;
    }
}
