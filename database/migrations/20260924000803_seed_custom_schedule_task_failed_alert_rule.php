<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「自定义定时任务」验收方决定第 2 条：交付时预置一条「自定义定时
 * 任务失败」告警规则，默认关闭（`enabled=false`）——站长需要时自己去
 * 「告警规则」页启用并按需调整阈值/收件邮箱，本迁移只保证这条规则开箱
 * 存在，不强加通知。
 *
 * 指标 `custom_schedule.task_failed`（`tag=''`，全局聚合）由
 * `app\common\job\CustomSchedule\RunJob` 在任务执行失败时写入
 * （`MetricsService::incrementCounter()`），已登记进
 * `MetricsService::KNOWN_METRICS`，`AlertRuleService::allowedMetrics()`
 * 据此自动放行，不需要另外改白名单。
 *
 * 字段取值：`aggregate=count`（计数类指标，非耗时类直方图）、
 * `window_minutes=5`、`comparator=gte`、`threshold=1`（窗口内出现任意一次
 * 失败即满足）、`consecutive_required=1`（不要求连续多次，任意一次评估
 * 命中即触发）、`cooldown_seconds=3600`（同一状态一小时内只通知一次，
 * 避免故障未解决期间反复来信）、`channel=mail`、`channel_target=''`
 * （留空，站长启用时自己填收件邮箱——`AlertRuleService` 对 `channel_target`
 * 只做长度校验，不强制非空，见该类文档）。
 *
 * **存在性检查**：`alert_rule.name` 没有唯一索引约束（后台 CRUD 允许
 * 重名），本迁移按名称查重再插入，避免 `migrate:run` 之外的人工重跑
 * 场景下产生重复行；`down()` 同样按名称删除，与
 * `SeedDashboardScheduleLock`/`SeedCustomScheduleDispatchScheduleLock`
 * 的既定写法一致（用 `up()`/`down()` 而非 `change()`，因为 `insert()`
 * 不会被 phinx 自动逆向）。
 */
final class SeedCustomScheduleTaskFailedAlertRule extends Migrator
{
    private const RULE_NAME = '自定义定时任务失败';

    public function up(): void
    {
        $existing = $this->fetchRow(
            "SELECT `id` FROM `alert_rule` WHERE `name` = '" . self::RULE_NAME . "'",
        );
        if ($existing !== false) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        $this->table('alert_rule')->insert([
            'name'                     => self::RULE_NAME,
            'metric'                   => 'custom_schedule.task_failed',
            'aggregate'                => 'count',
            'tag'                      => '',
            'window_minutes'           => 5,
            'comparator'               => 'gte',
            'threshold'                => 1,
            'consecutive_required'     => 1,
            'cooldown_seconds'         => 3600,
            'channel'                  => 'mail',
            'channel_target'           => '',
            'enabled'                  => false,
            'state'                    => 'normal',
            'consecutive_count'        => 0,
            'last_value'               => null,
            'last_evaluated_at'        => null,
            'last_trigger_notified_at' => null,
            'last_recover_notified_at' => null,
            'created_at'               => $now,
            'updated_at'               => $now,
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM `alert_rule` WHERE `name` = '" . self::RULE_NAME . "'");
    }
}
