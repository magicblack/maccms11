<?php

declare(strict_types=1);

namespace migration\step;

use app\common\enum\AlertChannel;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\V10Tables;
use think\facade\Db;

/**
 * v10 告警规则 `mac_monitor_alert_rule` → `alert_rule`、告警事件 `mac_monitor_alert_event` → `alert_event`（，表结构见 v10
 * `install.sql:2128-2178`）。v10 配好的告警升级后照常工作：启用状态、渠道、阈值、持续/静默/恢复、检测模式原样保留。
 *
 * | v10 | v11 |
 * |---|---|
 * | `rule_status`/`rule_source`/`rule_agg`/`rule_window_min`/`rule_op`/`rule_threshold` | `enabled`/`source`/`aggregate`/`window_minutes`/`comparator`/`threshold` |
 * | `rule_metric`（`指标|维度`） | `metric`/`tag`（第一个 `|` 前后拆开，同 `monitor_metric` 步骤） |
 * | `rule_for_min`/`rule_severity`/`rule_silence_min`/`rule_recover_min`/`rule_detect_mode`/`rule_detect_param` | 同名去前缀 |
 * | `rule_channels`（逗号分隔） | `channels`：v10 的 `email` 改名 `mail`，不认识的渠道丢弃 |
 * | `rule_time_add`/`rule_time` | `created_at`/`updated_at` |
 * | `event_*`、`rule_name` 快照 | `alert_event` 同名列；`event_status` 1/2/3 → `triggered`/`recovered`/`acknowledged`；`event_fingerprint` 不迁 |
 *
 * 源表存在时先清空 v11 的两张表再按原 id 写入（v10 数据为准：v10 自己的推荐规则种子也在源表里，保留 v11 出厂种子会重复）；
 * 重复执行结果不变。源表不存在（旧版 v10）时跳过，v11 出厂推荐规则保留。v10 的评估运行期状态（`monitor_state`）不迁，
 * 迁移后第一轮评估重新计时；活跃事件（`event_end_ts=0`）照常在条件消失后判恢复。
 */
final class MonitorAlertStep implements Step
{
    private const CHUNK = 1000;

    public function name(): string
    {
        return 'monitor_alert';
    }

    public function precheck(Report $report): void
    {
        foreach (['monitor_alert_rule', 'monitor_alert_event'] as $table) {
            if (!V10Tables::exists($table)) {
                continue;
            }
            $count = (int) self::v10()->name($table)->count();
            $report->info($this->name(), ReportCode::MONITOR_ALERT_MIGRATED, 'mac_' . $table, 0, "mac_{$table} {$count} 行，迁入告警");
        }
    }

    public function run(Report $report): void
    {
        if (!V10Tables::exists('monitor_alert_rule')) {
            return;
        }

        /** @var array<int, array<string, mixed>> $rules */
        $rules = self::v10()->name('monitor_alert_rule')->order('rule_id', 'asc')->select()->toArray();
        $rows  = array_map(self::ruleRow(...), $rules);

        $events = 0;
        Db::transaction(function () use ($rows, &$events): void {
            Db::name('alert_event')->delete(true);
            Db::name('alert_rule')->delete(true);
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                Db::name('alert_rule')->insertAll($chunk);
            }
            if (V10Tables::exists('monitor_alert_event')) {
                $events = $this->copyEvents();
            }
        });

        $report->info($this->name(), ReportCode::MONITOR_ALERT_MIGRATED, 'mac_monitor_alert_rule', 0, sprintf('mac_monitor_alert_rule 迁入 %d 条（启用 %d 条）', count($rows), count(array_filter($rows, static fn (array $r): bool => $r['enabled'] === 1))));
        $report->info($this->name(), ReportCode::MONITOR_ALERT_MIGRATED, 'mac_monitor_alert_event', 0, "mac_monitor_alert_event 迁入 {$events} 条");
    }

    private function copyEvents(): int
    {
        $written = 0;
        $lastId  = 0;
        while (true) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = self::v10()->name('monitor_alert_event')->where('event_id', '>', $lastId)->order('event_id', 'asc')->limit(self::CHUNK)->select()->toArray();
            if ($rows === []) {
                break;
            }
            $lastId = (int) $rows[array_key_last($rows)]['event_id'];
            Db::name('alert_event')->insertAll(array_map(self::eventRow(...), $rows));
            $written += count($rows);
        }

        return $written;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function ruleRow(array $row): array
    {
        $key  = (string) $row['rule_metric'];
        $pos  = strpos($key, '|');
        $now  = date('Y-m-d H:i:s');
        $time = static fn (mixed $ts): string => (int) $ts > 0 ? date('Y-m-d H:i:s', (int) $ts) : $now;

        return [
            'id'              => (int) $row['rule_id'],
            'name'            => mb_substr((string) $row['rule_name'], 0, 100),
            'enabled'         => (int) $row['rule_status']    === 1 ? 1 : 0,
            'source'          => (string) $row['rule_source'] === 'analytics' ? 'analytics' : 'metric',
            'metric'          => $pos                         === false ? $key : substr($key, 0, $pos),
            'tag'             => $pos                         === false ? '' : substr($key, $pos + 1),
            'aggregate'       => (string) $row['rule_agg'],
            'window_minutes'  => max(1, (int) $row['rule_window_min']),
            'comparator'      => in_array((string) $row['rule_op'], ['gt', 'gte', 'lt', 'lte'], true) ? (string) $row['rule_op'] : 'gt',
            'threshold'       => (string) $row['rule_threshold'],
            'for_minutes'     => (int) $row['rule_for_min'],
            'severity'        => min(3, max(1, (int) $row['rule_severity'])),
            'silence_minutes' => (int) $row['rule_silence_min'],
            'recover_minutes' => (int) $row['rule_recover_min'],
            'channels'        => implode(',', self::channels((string) $row['rule_channels'])),
            'channel_target'  => '',
            'detect_mode'     => (string) $row['rule_detect_mode'],
            'detect_param'    => (string) $row['rule_detect_param'],
            'created_at'      => $time($row['rule_time_add']),
            'updated_at'      => $time($row['rule_time']),
        ];
    }

    /**
     * v10 渠道名 → v11：`email` 改名 `mail`，其余同名；去重，不认识的丢弃（v10 `AlertNotifier::parseChannels()` 同样丢弃）。
     *
     * @return list<string>
     */
    private static function channels(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $one) {
            $one = strtolower(trim($one));
            $one = $one === 'email' ? AlertChannel::Mail->value : $one;
            if ($one !== '' && AlertChannel::tryFrom($one) !== null && !in_array($one, $out, true)) {
                $out[] = $one;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function eventRow(array $row): array
    {
        $start = (int) $row['event_start_ts'];

        return [
            'id'            => (int) $row['event_id'],
            'alert_rule_id' => (int) $row['rule_id'],
            'rule_name'     => mb_substr((string) $row['rule_name'], 0, 100),
            'metric'        => mb_substr((string) $row['event_metric'], 0, 64),
            'severity'      => min(3, max(1, (int) $row['event_severity'])),
            'status'        => [1 => 'triggered', 2 => 'recovered', 3 => 'acknowledged'][(int) $row['event_status']] ?? 'recovered',
            'value'         => (string) $row['event_value'],
            'baseline'      => (string) $row['event_baseline'],
            'threshold'     => (string) $row['event_threshold'],
            'summary'       => mb_substr((string) $row['event_summary'], 0, 500),
            'start_ts'      => $start,
            'last_ts'       => (int) $row['event_last_ts'],
            'end_ts'        => (int) $row['event_end_ts'],
            'notify_ts'     => (int) $row['event_notify_ts'],
            'notify_cnt'    => (int) $row['event_notify_cnt'],
            'notify_result' => mb_substr((string) $row['event_notify_result'], 0, 500),
            'created_at'    => date('Y-m-d H:i:s', $start > 0 ? $start : time()),
        ];
    }

    private static function v10(): \think\db\Query
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');

        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query;
    }
}
