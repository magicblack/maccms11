<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\enum\AlertComparator;
use think\facade\Db;
use think\facade\Log;

/**
 * 告警规则引擎：遍历启用的规则，评估 → 持续判定 → 开/关事件 → 投递通知。
 *
 * - **节奏**：`metric` 规则每分钟（`alert:evaluate`、`api.php/monitor/cron` 的 `alert` 阶段），`analytics` 规则每小时
 *   （`alert:evaluate --source=analytics`、`anomaly` 阶段），v10 `MonitorCron.php:88-104`。
 * - **取值**：metric 见 {@see AlertMetricSource}，analytics 见 {@see AlertAnalyticsAnomaly}；返回 null（样本不足、数据源不可用）时跳过这一轮，
 *   既不告警也不判恢复。
 * - **持续**（v10 `handleHit()`，:217-266）：用「开始满足的时刻」而不是「连续命中次数」计时，cron 漏跑一次不会破坏语义；两次命中间隔超过
 *   {@see SEQUENCE_BREAK_SEC} 视为序列断裂、重新计时（停了两小时的 cron 恢复后不会立刻炸出假告警）。analytics 规则每小时才评估一次，
 *   不走持续判定，命中即触发。
 * - **恢复**（v10 `handleClear()`，:274-318）：有活跃事件时，连续 `recover_minutes` 分钟不满足才把事件标成已恢复（`end_ts`）并发恢复通知。
 * - **事件**（v10 `fire()`，:340-420）：同一规则最多一条活跃事件（`end_ts=0`）。首次触发一定通知；已有活跃事件时更新现值，距上次通知不足
 *   `silence_minutes` 不外发（`silence_minutes=0` 每轮都发）。只有真的发出去了才推进 `notify_ts`/`notify_cnt`，被预算或熔断挡下的不算通知过。
 *
 * 评估运行期状态（`pending_since`/`pending_last_hit`/`recover_since`）存在规则行里（v10 存 `monitor_state` 表，v11 无状态铁律，库是共享的）。
 * v10 靠唯一键 `uk_active(fingerprint, end_ts)` 保证单活跃事件，v11 在事务里锁住规则行后再查/插（迁入的历史事件可能同指纹同结束时间，唯一键会撞）。
 *
 * 单条规则出错（数据异常等）只记日志、计入 `errored`，不影响同轮其它规则（v10 `run()` 的 try/catch）。
 *
 * @phpstan-type AlertStat array{evaluated: int, skipped: int, errored: int, triggered: int, recovered: int, notified: int, suppressed: int}
 */
final class AlertEvaluateService
{
    /** v10 `SEQUENCE_BREAK_SEC`：cron 每分钟一次，留 3 倍余量。 */
    public const SEQUENCE_BREAK_SEC = 180;

    /** @var list<string> */
    public const SOURCES = ['metric', 'analytics'];

    public function __construct(
        private readonly AlertMetricSource $metricSource,
        private readonly AlertAnalyticsAnomaly $analytics,
        private readonly AlertDispatcher $dispatcher,
        private readonly AlertNotifyGuard $guard,
    ) {
    }

    /**
     * @return AlertStat
     */
    public function evaluateAll(string $source = 'metric', ?int $now = null): array
    {
        $now    = $now ?? time();
        $source = $source === 'analytics' ? 'analytics' : 'metric';
        $this->guard->beginRun();

        $stat = ['evaluated' => 0, 'skipped' => 0, 'errored' => 0, 'triggered' => 0, 'recovered' => 0, 'notified' => 0, 'suppressed' => 0];

        /** @var array<int, array<string, mixed>> $rules */
        $rules = Db::name('alert_rule')->where('enabled', 1)->where('source', $source)->order('id', 'asc')->select()->toArray();
        foreach ($rules as $rule) {
            try {
                $res = $this->evaluate($rule, $now);
                if ($res === null) {
                    ++$stat['skipped'];

                    continue;
                }
                ++$stat['evaluated'];
                Db::name('alert_rule')->where('id', (int) $rule['id'])->update([
                    'last_value'        => $res['value'],
                    'last_evaluated_at' => date('Y-m-d H:i:s', $now),
                ]);
                if ($res['hit']) {
                    $this->handleHit($rule, $res, $now, $stat);
                } else {
                    $this->handleClear($rule, $now, $stat);
                }
            } catch (\Throwable $e) {
                ++$stat['errored'];
                Log::error(sprintf('alert:evaluate 规则 id=%d（%s）评估失败，已跳过本条：%s', (int) $rule['id'], (string) $rule['name'], $e->getMessage()));
            }
        }

        return $stat;
    }

    /**
     * @param array<string, mixed> $rule
     *
     * @return array{hit: bool, value: float, baseline: float, summary: string}|null null = 样本不足，跳过（不是「没超阈」）
     */
    public function evaluate(array $rule, int $now): ?array
    {
        if ((string) $rule['source'] === 'analytics') {
            $r = $this->analytics->detect($rule, $now);

            return $r === null ? null : ['hit' => $r['hit'], 'value' => $r['value'], 'baseline' => $r['baseline'], 'summary' => $r['summary']];
        }

        $r = $this->metricSource->evaluate($rule, $now);
        if ($r === null) {
            return null;
        }
        $comparator = AlertComparator::tryFrom((string) $rule['comparator']) ?? AlertComparator::Gt;

        return ['hit' => $comparator->satisfiedBy($r['value'], (float) $rule['threshold']), 'value' => $r['value'], 'baseline' => 0.0, 'summary' => $r['summary']];
    }

    /**
     * @param array<string, mixed>                                              $rule
     * @param array{hit: bool, value: float, baseline: float, summary: string} $res
     * @param AlertStat                                                         $stat
     */
    private function handleHit(array $rule, array $res, int $now, array &$stat): void
    {
        $ruleId = (int) $rule['id'];

        if ((string) $rule['source'] === 'analytics') {
            Db::name('alert_rule')->where('id', $ruleId)->update(['recover_since' => 0]);
            $this->fire($rule, $res, $now, $now, $stat);

            return;
        }

        $since   = (int) $rule['pending_since'];
        $lastHit = (int) $rule['pending_last_hit'];
        if ($since === 0 || $now - $lastHit > self::SEQUENCE_BREAK_SEC) {
            // 首次命中，或者观测序列断了 -> 重新开始计时
            $since = $now;
        }
        Db::name('alert_rule')->where('id', $ruleId)->update(['pending_since' => $since, 'pending_last_hit' => $now]);

        if ($now - $since < max(0, (int) $rule['for_minutes']) * 60) {
            return;
        }

        Db::name('alert_rule')->where('id', $ruleId)->update(['recover_since' => 0]);
        $this->fire($rule, $res, $since, $now, $stat);
    }

    /**
     * @param array<string, mixed> $rule
     * @param AlertStat            $stat
     */
    private function handleClear(array $rule, int $now, array &$stat): void
    {
        $ruleId = (int) $rule['id'];
        Db::name('alert_rule')->where('id', $ruleId)->update(['pending_since' => 0, 'pending_last_hit' => 0]);

        $active = self::activeEvent($ruleId);
        if ($active === null) {
            return;
        }

        $since = (int) $rule['recover_since'];
        if ($since === 0) {
            $since = $now;
            Db::name('alert_rule')->where('id', $ruleId)->update(['recover_since' => $now]);
        }
        if ($now - $since < max(0, (int) $rule['recover_minutes']) * 60) {
            return;
        }

        Db::name('alert_event')->where('id', (int) $active['id'])->update(['status' => 'recovered', 'end_ts' => $now]);
        Db::name('alert_rule')->where('id', $ruleId)->update(['recover_since' => 0]);
        ++$stat['recovered'];

        $active['end_ts'] = $now;
        $delivery         = $this->dispatcher->notify($active, $rule, true, $now);
        if ($delivery['sent'] !== []) {
            ++$stat['notified'];
        }
        $this->recordDelivery((int) $active['id'], $delivery, $now, false);
    }

    /**
     * 开启或更新一条告警事件。
     *
     * @param array<string, mixed>                                              $rule
     * @param array{hit: bool, value: float, baseline: float, summary: string} $res
     * @param AlertStat                                                         $stat
     */
    private function fire(array $rule, array $res, int $since, int $now, array &$stat): void
    {
        $ruleId  = (int) $rule['id'];
        $summary = mb_substr($res['summary'], 0, 500);

        [$event, $created] = Db::transaction(static function () use ($rule, $ruleId, $res, $summary, $since, $now): array {
            Db::name('alert_rule')->where('id', $ruleId)->lock(true)->value('id');
            $active = self::activeEvent($ruleId);
            if ($active !== null) {
                // 已有活跃事件：更新现值（后台看得到最新值），是否重复提醒由静默窗口决定
                Db::name('alert_event')->where('id', (int) $active['id'])->update(['last_ts' => $now, 'value' => $res['value'], 'summary' => $summary]);
                $active['value']   = $res['value'];
                $active['summary'] = $summary;

                return [$active, false];
            }

            $row = [
                'alert_rule_id' => $ruleId,
                'rule_name'     => (string) $rule['name'],
                'metric'        => (string) $rule['tag'] !== '' ? $rule['metric'] . '|' . $rule['tag'] : (string) $rule['metric'],
                'severity'      => (int) $rule['severity'],
                'status'        => 'triggered',
                'value'         => $res['value'],
                'baseline'      => $res['baseline'],
                'threshold'     => (float) $rule['threshold'],
                'summary'       => $summary,
                'start_ts'      => $since,
                'last_ts'       => $now,
                'end_ts'        => 0,
                'notify_ts'     => 0,
                'notify_cnt'    => 0,
                'notify_result' => '',
                'created_at'    => date('Y-m-d H:i:s', $now),
            ];
            $row['id'] = (int) Db::name('alert_event')->insertGetId($row);

            return [$row, true];
        });

        if ($created) {
            ++$stat['triggered'];
        } else {
            $silenceSec = max(0, (int) $rule['silence_minutes']) * 60;
            $lastNotify = (int) $event['notify_ts'];
            if ($silenceSec > 0 && $lastNotify > 0 && $now - $lastNotify < $silenceSec) {
                // 静默窗口内：数据库已更新，但不外发
                ++$stat['suppressed'];

                return;
            }
        }

        $delivery = $this->dispatcher->notify($event, $rule, false, $now);
        $sent     = $delivery['sent'] !== [];
        ++$stat[$sent ? 'notified' : 'suppressed'];
        $this->recordDelivery((int) $event['id'], $delivery, $now, $sent);
    }

    /**
     * 写回投递结果。只有真的发出去了才推进 `notify_ts`/`notify_cnt`——否则被预算/熔断挡下的那一条会被当成「已经通知过」，
     * 进入静默窗口，等于彻底丢掉。
     *
     * @param array{sent: list<string>, failed: list<string>, skipped: list<string>} $delivery
     */
    private function recordDelivery(int $eventId, array $delivery, int $now, bool $advanceNotifyTs): void
    {
        $update = ['notify_result' => AlertDispatcher::resultText($delivery)];
        if ($advanceNotifyTs) {
            $update['notify_ts']  = $now;
            $update['notify_cnt'] = Db::raw('`notify_cnt` + 1');
        }

        Db::name('alert_event')->where('id', $eventId)->update($update);
    }

    /** @return array<string, mixed>|null */
    private static function activeEvent(int $ruleId): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('alert_event')->where('alert_rule_id', $ruleId)->where('end_ts', 0)->order('id', 'desc')->find();

        return $row;
    }
}
