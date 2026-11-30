<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：告警规则与事件照 v10（`install.sql:2128-2178` 的 `mac_monitor_alert_rule`/`mac_monitor_alert_event`）。
 *
 * `alert_rule`：补数据源、严重度、持续/静默/恢复分钟、多渠道、检测模式与参数，以及评估运行期状态（v10 存 `monitor_state`，
 * v11 存规则行）；阈值与最近值改 `decimal(18,4)`。既有行换算后删掉 v11 旧的连续次数/冷却秒/单渠道/状态列：
 * `channels = channel`、`for_minutes = consecutive_required - 1`、`silence_minutes = ceil(cooldown_seconds / 60)`、
 * `recover_minutes = 0`（旧语义首次不满足即恢复）。
 *
 * `alert_event`：改成 v10「一条事件一行、触发到恢复原地更新」——补规则名快照、指标、严重度、基线、摘要、起止时间、通知时间/次数/结果；
 * 值与阈值改 `decimal(18,4)`；删掉 `comparator`/`channel`/`notify_ok`/`notify_reason`（结果并入 `notify_result`）。既有行一律视为已结束。
 *
 * 可逆、幂等：逐列判断是否存在；down 反向换算后恢复旧列（严重度、多渠道、检测参数等 v11 旧结构没有的信息丢弃）。
 */
final class AlertRuleEventV10 extends Migrator
{
    public function up(): void
    {
        $this->upRule();
        $this->upEvent();
    }

    public function down(): void
    {
        $this->downEvent();
        $this->downRule();
    }

    private function upRule(): void
    {
        $table   = $this->table('alert_rule');
        $columns = [
            'source'           => ['string', ['limit' => 16, 'null' => false, 'default' => 'metric', 'comment' => '数据源 metric|analytics', 'after' => 'enabled']],
            'severity'         => ['integer', ['limit' => 255, 'signed' => false, 'null' => false, 'default' => 2, 'comment' => '严重度 1提示 2警告 3严重', 'after' => 'threshold']],
            'for_minutes'      => ['integer', ['signed' => false, 'null' => false, 'default' => 3, 'comment' => '持续 N 分钟才触发', 'after' => 'severity']],
            'silence_minutes'  => ['integer', ['signed' => false, 'null' => false, 'default' => 30, 'comment' => '同一事件重复通知的最小间隔（分钟）', 'after' => 'for_minutes']],
            'recover_minutes'  => ['integer', ['signed' => false, 'null' => false, 'default' => 3, 'comment' => '连续 N 分钟不满足才判恢复', 'after' => 'silence_minutes']],
            'channels'         => ['string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '逗号分隔的通知渠道（AlertChannel）', 'after' => 'recover_minutes']],
            'detect_mode'      => ['string', ['limit' => 16, 'null' => false, 'default' => 'threshold', 'comment' => 'threshold|yoy|mom|zscore|zerodrop', 'after' => 'channel_target']],
            'detect_param'     => ['string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => 'JSON 检测参数', 'after' => 'detect_mode']],
            'pending_since'    => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '运行期：本轮持续满足的起点（UNIX 秒，0=未在计时）']],
            'pending_last_hit' => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '运行期：最近一次满足条件的时间（序列断裂判定）']],
            'recover_since'    => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '运行期：恢复计时起点（0=未在计时）']],
        ];
        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }
        $table->changeColumn('threshold', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '阈值'])
            ->changeColumn('last_value', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => true, 'default' => null, 'comment' => '最近一次评估的值（从未评估过为 NULL）'])
            ->update();

        if ($this->table('alert_rule')->hasColumn('channel')) {
            $this->execute('UPDATE `alert_rule` SET `channels` = `channel`, `for_minutes` = GREATEST(CAST(`consecutive_required` AS SIGNED) - 1, 0),'
                . ' `silence_minutes` = LEAST(CEIL(`cooldown_seconds` / 60), 1440), `recover_minutes` = 0');
        }
        $table = $this->table('alert_rule');
        foreach (['channel', 'consecutive_required', 'cooldown_seconds', 'state', 'consecutive_count', 'last_trigger_notified_at', 'last_recover_notified_at'] as $name) {
            if ($table->hasColumn($name)) {
                $table->removeColumn($name);
            }
        }
        $table->update();
    }

    private function upEvent(): void
    {
        $table   = $this->table('alert_event');
        $columns = [
            'rule_name'     => ['string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '规则名快照，规则删除后历史仍可读', 'after' => 'alert_rule_id']],
            'metric'        => ['string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '指标键', 'after' => 'rule_name']],
            'severity'      => ['integer', ['limit' => 255, 'signed' => false, 'null' => false, 'default' => 2, 'comment' => '严重度 1提示 2警告 3严重', 'after' => 'metric']],
            'baseline'      => ['decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '基线值（运营数据异常检测用）', 'after' => 'value']],
            'summary'       => ['string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '评估摘要', 'after' => 'threshold']],
            'start_ts'      => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '开始时间（UNIX 秒）', 'after' => 'summary']],
            'last_ts'       => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '最近一次仍满足条件', 'after' => 'start_ts']],
            'end_ts'        => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=活跃中；>0=恢复时间', 'after' => 'last_ts']],
            'notify_ts'     => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '上次外发通知时间', 'after' => 'end_ts']],
            'notify_cnt'    => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已外发通知次数', 'after' => 'notify_ts']],
            'notify_result' => ['string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '最近一次投递结果，不含凭据', 'after' => 'notify_cnt']],
        ];
        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }
        $table->changeColumn('value', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '触发时（或最近一次）的实际值'])
            ->changeColumn('threshold', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '阈值快照'])
            ->changeColumn('status', 'string', ['limit' => 16, 'null' => false, 'default' => 'triggered', 'comment' => 'triggered 触发中 / recovered 已恢复 / acknowledged 已确认'])
            ->update();
        if (!$this->table('alert_event')->hasIndex(['alert_rule_id', 'end_ts'])) {
            $this->table('alert_event')->addIndex(['alert_rule_id', 'end_ts'], ['name' => 'idx_alert_event_rule_end'])->update();
        }
        if (!$this->table('alert_event')->hasIndex(['status', 'start_ts'])) {
            $this->table('alert_event')->addIndex(['status', 'start_ts'], ['name' => 'idx_alert_event_status_start'])->update();
        }

        if ($this->table('alert_event')->hasColumn('notify_reason')) {
            // 时间戳在 PHP 里按应用时区换算（库里的 created_at 是应用本地时间；MySQL 的 UNIX_TIMESTAMP() 按会话时区算，两者可能不同）。
            $rows = $this->fetchAll('SELECT e.`id`, e.`created_at`, e.`notify_ok`, e.`channel`, e.`notify_reason`, e.`status`, r.`name`, r.`metric`'
                . ' FROM `alert_event` e LEFT JOIN `alert_rule` r ON r.`id` = e.`alert_rule_id`');
            foreach ($rows as $row) {
                $ts = (int) strtotime((string) $row['created_at']);
                $ok = (int) $row['notify_ok'] === 1;
                $this->execute(
                    'UPDATE `alert_event` SET `rule_name` = ?, `metric` = ?, `start_ts` = ?, `last_ts` = ?, `end_ts` = ?, `notify_ts` = ?, `notify_cnt` = ?, `notify_result` = ?, `status` = ? WHERE `id` = ?',
                    [
                        mb_substr((string) ($row['name'] ?? ''), 0, 100), mb_substr((string) ($row['metric'] ?? ''), 0, 64), $ts, $ts, $ts, $ok ? $ts : 0, $ok ? 1 : 0,
                        mb_substr($ok ? 'sent:' . $row['channel'] : 'failed:' . $row['channel'] . ': ' . $row['notify_reason'], 0, 500),
                        (string) $row['status'] === 'triggered' ? 'recovered' : (string) $row['status'], (int) $row['id'],
                    ],
                );
            }
        }
        $table = $this->table('alert_event');
        foreach (['comparator', 'channel', 'notify_ok', 'notify_reason'] as $name) {
            if ($table->hasColumn($name)) {
                $table->removeColumn($name);
            }
        }
        $table->update();
    }

    private function downEvent(): void
    {
        $table   = $this->table('alert_event');
        $columns = [
            'comparator'    => ['string', ['limit' => 8, 'null' => false, 'default' => '', 'comment' => '事件发生当时规则的比较符快照', 'after' => 'threshold']],
            'channel'       => ['string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '事件发生当时规则的通知渠道快照', 'after' => 'comparator']],
            'notify_ok'     => ['boolean', ['null' => false, 'default' => false, 'comment' => '通知是否投递成功', 'after' => 'channel']],
            'notify_reason' => ['string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '通知结果分类原因，不含任何凭据明文', 'after' => 'notify_ok']],
        ];
        $restore = !$table->hasColumn('notify_reason');
        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }
        $table->update();
        if ($restore && $this->table('alert_event')->hasColumn('notify_result')) {
            $this->execute('UPDATE `alert_event` e LEFT JOIN `alert_rule` r ON r.`id` = e.`alert_rule_id` SET'
                . " e.`comparator` = COALESCE(r.`comparator`, 'gt'), e.`channel` = LEFT(COALESCE(NULLIF(SUBSTRING_INDEX(r.`channels`, ',', 1), ''), 'mail'), 16),"
                . " e.`notify_ok` = IF(e.`notify_cnt` > 0, 1, 0), e.`notify_reason` = IF(e.`notify_cnt` > 0, 'ok', LEFT(e.`notify_result`, 255)),"
                . ' e.`value` = LEAST(GREATEST(ROUND(e.`value`), 0), 4294967295), e.`threshold` = LEAST(GREATEST(ROUND(e.`threshold`), 0), 4294967295)');
        }
        $table = $this->table('alert_event');
        $table->changeColumn('value', 'integer', ['signed' => false, 'null' => false, 'comment' => '触发/恢复当时的观测次数'])
            ->changeColumn('threshold', 'integer', ['signed' => false, 'null' => false, 'comment' => '事件发生当时规则的阈值快照'])
            ->changeColumn('status', 'string', ['limit' => 16, 'null' => false, 'comment' => 'triggered/recovered'])
            ->update();
        foreach (['idx_alert_event_rule_end', 'idx_alert_event_status_start'] as $index) {
            if ($this->table('alert_event')->hasIndexByName($index)) {
                $this->table('alert_event')->removeIndexByName($index)->update();
            }
        }
        $table = $this->table('alert_event');
        foreach (['rule_name', 'metric', 'severity', 'baseline', 'summary', 'start_ts', 'last_ts', 'end_ts', 'notify_ts', 'notify_cnt', 'notify_result'] as $name) {
            if ($table->hasColumn($name)) {
                $table->removeColumn($name);
            }
        }
        $table->update();
    }

    private function downRule(): void
    {
        $table   = $this->table('alert_rule');
        $columns = [
            'consecutive_required'     => ['integer', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '连续满足多少次评估周期后才触发', 'after' => 'threshold']],
            'cooldown_seconds'         => ['integer', ['signed' => false, 'null' => false, 'default' => 300, 'comment' => '同一状态在此秒数内只通知一次', 'after' => 'consecutive_required']],
            'channel'                  => ['string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => 'mail/notify，见 AlertChannel', 'after' => 'cooldown_seconds']],
            'state'                    => ['string', ['limit' => 16, 'null' => false, 'default' => 'normal', 'comment' => '运行时状态：normal/firing', 'after' => 'enabled']],
            'consecutive_count'        => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当前连续满足次数（运行时状态）', 'after' => 'state']],
            'last_trigger_notified_at' => ['datetime', ['null' => true, 'default' => null, 'comment' => '最近一次「触发」通知发出的时间，冷却期判定用（运行时状态）', 'after' => 'last_evaluated_at']],
            'last_recover_notified_at' => ['datetime', ['null' => true, 'default' => null, 'comment' => '最近一次「恢复」通知发出的时间，冷却期判定用（运行时状态）', 'after' => 'last_trigger_notified_at']],
        ];
        $restore = !$table->hasColumn('channel');
        foreach ($columns as $name => [$type, $options]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, $options);
            }
        }
        $table->update();
        if ($restore && $this->table('alert_rule')->hasColumn('channels')) {
            $this->execute("UPDATE `alert_rule` SET `channel` = LEFT(COALESCE(NULLIF(SUBSTRING_INDEX(`channels`, ',', 1), ''), 'mail'), 16),"
                . ' `consecutive_required` = LEAST(`for_minutes` + 1, 100), `cooldown_seconds` = GREATEST(`silence_minutes` * 60, 1),'
                . ' `threshold` = LEAST(GREATEST(ROUND(`threshold`), 0), 1000000000), `last_value` = IF(`last_value` IS NULL, NULL, LEAST(GREATEST(ROUND(`last_value`), 0), 4294967295)),'
                . " `aggregate` = IF(`aggregate` IN ('count', 'sum'), `aggregate`, 'count')");
        }
        $this->table('alert_rule')
            ->changeColumn('threshold', 'integer', ['signed' => false, 'null' => false, 'comment' => '阈值（窗口内观测次数）'])
            ->changeColumn('last_value', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '最近一次评估读到的观测次数（运行时状态，从未评估过为 NULL）'])
            ->update();
        $table = $this->table('alert_rule');
        foreach (['source', 'severity', 'for_minutes', 'silence_minutes', 'recover_minutes', 'channels', 'detect_mode', 'detect_param', 'pending_since', 'pending_last_hit', 'recover_since'] as $name) {
            if ($table->hasColumn($name)) {
                $table->removeColumn($name);
            }
        }
        $table->update();
    }
}
