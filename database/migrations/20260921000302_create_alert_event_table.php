<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 告警事件（阶段 17「监控与安全」计划任务包 17C「告警规则与事件」）：
 * `alert_rule` 每次真正触发/恢复通知时追加一行（不是每次评估周期都写,
 * 冷却期内被抑制的评估不产生本表行,见 `AlertEvaluateService` 类文档）。
 *
 * `threshold`/`comparator`/`channel` 是事件发生当时 `alert_rule` 对应
 * 列的快照——规则之后被修改不影响历史事件的可读性（同
 * `ai_suggestion.original_value` 类快照字段的既定思路）。
 *
 * `notify_ok`/`notify_reason`：通知渠道的投递结果，`notify_reason` 只存
 * 非敏感的分类原因字符串（如 `ok`/`host_blocked`/`timeout`，见
 * `app\common\service\alert\AlertNotifier`），不落任何凭据。
 *
 * 保留期由 `php think alert:prune --days=N` 清理（下限不可为 0，见
 * `app\common\service\alert\AlertPruneService`）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateAlertEventTable extends Migrator
{
    public function change(): void
    {
        $this->table('alert_event', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '告警事件（阶段17C，由 alert:evaluate 写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '事件 ID'])
            ->addColumn('alert_rule_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '所属规则 alert_rule.id'])
            ->addColumn('status', 'string', ['limit' => 16, 'null' => false, 'comment' => 'triggered/recovered'])
            ->addColumn('value', 'integer', ['signed' => false, 'null' => false, 'comment' => '触发/恢复当时的观测次数'])
            ->addColumn('threshold', 'integer', ['signed' => false, 'null' => false, 'comment' => '事件发生当时规则的阈值快照'])
            ->addColumn('comparator', 'string', ['limit' => 8, 'null' => false, 'comment' => '事件发生当时规则的比较符快照'])
            ->addColumn('channel', 'string', ['limit' => 16, 'null' => false, 'comment' => '事件发生当时规则的通知渠道快照'])
            ->addColumn('notify_ok', 'boolean', ['null' => false, 'default' => false, 'comment' => '通知是否投递成功'])
            ->addColumn('notify_reason', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '通知结果分类原因，不含任何凭据明文'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['alert_rule_id', 'created_at'], ['name' => 'idx_alert_event_rule_created'])
            ->create();
    }
}
