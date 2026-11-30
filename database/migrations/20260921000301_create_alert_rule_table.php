<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 告警规则（阶段 17「监控与安全」计划任务包 17C「告警规则与事件」，取舍
 * 4：「告警通道复用阶段 10 的通知体系,不新写发信逻辑。告警规则的评估走
 * 定时命令,必须有抑制与去重」）。
 *
 * 数据源是 17B 的 `app\common\service\metric\MetricsService::
 * sumRecentMinutes()`（分钟级实时读取，不经过 `metric_hour`/`metric_day`
 * 两张滞后聚合表，见该方法文档「给 17C/17D 的读取契约」）——`metric`/`tag`/
 * `window_minutes` 三列即调用该方法的入参，比较对象固定是窗口内的观测
 * 次数（`count`），不支持对直方图类指标（`queue_job_duration`）的总和/
 * 均值做阈值判断（已知限制，见交付报告）。
 *
 * 字段口径：
 * - `metric`：取值见 `MetricsService::KNOWN_METRICS`（白名单，`AlertRuleService`
 *   直接引用该常量做校验,不在本表/校验层另外维护一份枚举字符串,避免
 *   17B 那种"两处清单容易漂移"的问题）。
 * - `tag`：为空字符串表示不区分标签的全局计数,不是 NULL。
 * - `comparator`：`gt`/`gte`/`lt`/`lte` 四选一白名单枚举（`app\common\
 *   enum\AlertComparator`），**不接受表达式**——计划原文明确写了这一点，
 *   表达式等于在后台开了一个求值器。
 * - `threshold`：非负整数（窗口内观测次数，天然是整数,不需要小数）。
 * - `consecutive_required`：连续满足该条件多少次评估周期后才真正触发,
 *   缓解单次抖动误报。
 * - `cooldown_seconds`：同一规则同一状态（触发/恢复）在这个秒数内只通知
 *   一次,取舍 4 的抑制与去重靠 `last_trigger_notified_at`/
 *   `last_recover_notified_at` 两列分别落实（按状态分列而不是共用一列,
 *   理由见 `AlertEvaluateService` 类文档）。
 * - `channel`/`channel_target`：`app\common\enum\AlertChannel`
 *   （`mail`/`notify`）+ 该渠道的目标（`mail` 时是收件邮箱地址,`notify`
 *   时未使用,留空）。
 * - `state`/`consecutive_count`/`last_value`/`last_evaluated_at`/
 *   `last_trigger_notified_at`/`last_recover_notified_at`：`alert:evaluate`
 *   的运行时状态,不是用户可写的配置字段（未登记进 `AlertRuleService::
 *   ALLOWED_KEYS`）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateAlertRuleTable extends Migrator
{
    public function change(): void
    {
        $this->table('alert_rule', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '告警规则（阶段17C）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '规则 ID'])
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false, 'comment' => '规则名称'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标名，见 MetricsService::KNOWN_METRICS'])
            ->addColumn('tag', 'string', ['limit' => 191, 'null' => false, 'default' => '', 'comment' => '指标下的细分维度，无细分维度为空字符串'])
            ->addColumn('window_minutes', 'integer', ['signed' => false, 'null' => false, 'default' => 5, 'comment' => 'sumRecentMinutes() 的评估窗口（分钟）'])
            ->addColumn('comparator', 'string', ['limit' => 8, 'null' => false, 'comment' => 'gt/gte/lt/lte 白名单枚举，见 AlertComparator'])
            ->addColumn('threshold', 'integer', ['signed' => false, 'null' => false, 'comment' => '阈值（窗口内观测次数）'])
            ->addColumn('consecutive_required', 'integer', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '连续满足多少次评估周期后才触发'])
            ->addColumn('cooldown_seconds', 'integer', ['signed' => false, 'null' => false, 'default' => 300, 'comment' => '同一状态在此秒数内只通知一次'])
            ->addColumn('channel', 'string', ['limit' => 16, 'null' => false, 'comment' => 'mail/notify，见 AlertChannel'])
            ->addColumn('channel_target', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '渠道目标（mail 时为收件邮箱地址）'])
            ->addColumn('enabled', 'boolean', ['null' => false, 'default' => true, 'comment' => '是否启用'])
            ->addColumn('state', 'string', ['limit' => 16, 'null' => false, 'default' => 'normal', 'comment' => '运行时状态：normal/firing'])
            ->addColumn('consecutive_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当前连续满足次数（运行时状态）'])
            ->addColumn('last_value', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '最近一次评估读到的观测次数（运行时状态，从未评估过为 NULL）'])
            ->addColumn('last_evaluated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次成功评估的时间（运行时状态）'])
            ->addColumn('last_trigger_notified_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次「触发」通知发出的时间，冷却期判定用（运行时状态）'])
            ->addColumn('last_recover_notified_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次「恢复」通知发出的时间，冷却期判定用（运行时状态）'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['enabled'], ['name' => 'idx_alert_rule_enabled'])
            ->create();
    }
}
