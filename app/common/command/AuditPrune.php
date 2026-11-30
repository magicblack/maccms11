<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\audit\AdminAuditPruneService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think audit:prune [--days=N]`（阶段 17「监控与安全」计划任务包
 * 17A，取舍 1/8）：清理 `admin_audit` 表里超过保留天数的行。
 *
 * **`--days` 下限 {@see AdminAuditPruneService::MIN_DAYS}（180），不是
 * 0**：与 `OpenAppLogPrune`/`PaymentCallbackLogPrune` 等把 `0` 当"不清理"
 * 的既有 prune 命令刻意不同，同 `StatPrune` 的既定写法（见
 * `AdminAuditPruneService` 类文档「取舍 8」）——`--days=0` 是非法输入，
 * 与负数、超上界同一处理方式，一律拒绝，不删除任何行。
 *
 * 真正的边界校验在 `AdminAuditPruneService::prune()`（Service 层），本类
 * 只负责参数解析、调用与输出。`filter_var()` 解析失败与
 * `AdminAuditPruneService` 抛出的越界异常都在这里统一捕获成非 0 退出码，
 * 不会变成未捕获异常。
 */
final class AuditPrune extends Command
{
    protected function configure(): void
    {
        $this->setName('audit:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, sprintf(
                '保留天数，超过则清理 admin_audit 表；下限 %d、上限 %d'
                . '（取舍 8：保留期下限不可为 0，且显著高于访问日志）；默认 %d',
                AdminAuditPruneService::MIN_DAYS,
                AdminAuditPruneService::MAX_DAYS,
                AdminAuditPruneService::DEFAULT_DAYS,
            ))
            ->setDescription('清理超过保留天数的管理员操作审计（admin_audit）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $daysOption = $input->getOption('days');

        if ($daysOption === null) {
            $days = AdminAuditPruneService::DEFAULT_DAYS;
        } else {
            // 防御性单行：`filter_var()` 解析失败返回 `false`，必须用
            // `=== false` 严格判断——PHP 会把裸的 `false` 当 0 参与后续的
            // `time() - $days * 86400`，阈值退化成"当前时刻"，
            // `DELETE WHERE created_at < 当前时刻` 会清空几乎整张表
            // （`StatPrune`/`PaymentCallbackLogPrune` 已踩过同一形态）。
            $filtered = filter_var($daysOption, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>--days 必须是整数</error>');

                return 1;
            }
            $days = $filtered;
        }

        try {
            $deleted = app(AdminAuditPruneService::class)->prune($days);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>已清理 %d 条超过 %d 天的管理员审计记录</info>', $deleted, $days));

        return 0;
    }
}
