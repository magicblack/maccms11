<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\enum\AlertChannel;
use app\common\service\ConfigService;

/**
 * 一条告警（或恢复）通知的投递（，照 v10 `AlertNotifier::notify()`/`renderTitle()`/`renderBody()`/`renderContext()`，
 * `AlertNotifier.php:64-133`、`:268-366`）。
 *
 * - 规则的**每个渠道各发一次**（`channels` 逗号分隔，按 {@see parseChannels()} 过滤非法与重复）；没有渠道时 `skipped: no channel configured`。
 * - 防护按 v10 两级（{@see AlertNotifyGuard}）：本轮条数/耗时、每小时预算按事件判定；熔断按渠道，熔断中的渠道跳过、不发请求。
 * - 传输由 {@see AlertNotifier::send()} 完成（mail/notify/五个外部渠道），本类只编排与渲染。
 *
 * 返回 `{sent, failed, skipped}`：`sent` 是发出成功的渠道名，`failed` 为 `渠道: 原因`，`skipped` 为跳过原因；
 * {@see resultText()} 把它拼成 v10 `event_notify_result` 的格式。
 */
final class AlertDispatcher
{
    public function __construct(
        private readonly AlertNotifier $notifier,
        private readonly AlertNotifyGuard $guard,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param array<string, mixed> $event 事件行（`metric`/`severity`/`value`/`threshold`/`summary`/`start_ts`/`end_ts`）
     * @param array<string, mixed> $rule  规则行（`name`/`comparator`/`channels`/`channel_target`）
     *
     * @return array{sent: list<string>, failed: list<string>, skipped: list<string>}
     */
    public function notify(array $event, array $rule, bool $isRecover, int $now): array
    {
        $out      = ['sent' => [], 'failed' => [], 'skipped' => []];
        $channels = self::parseChannels((string) ($rule['channels'] ?? ''));
        if ($channels === []) {
            $out['skipped'][] = 'no channel configured';

            return $out;
        }

        $skip = $this->guard->preflight(!$isRecover);
        if ($skip !== null) {
            $out['skipped'][] = $skip;

            return $out;
        }

        $title   = $this->renderTitle($event, $rule, $isRecover);
        $body    = self::renderBody($event, $rule, $isRecover, $now);
        $context = self::renderContext($event, $rule, $isRecover);

        $startedMs = $this->guard->nowMs();
        foreach ($channels as $channel) {
            if ($this->guard->circuitOpen($channel)) {
                $out['skipped'][] = $channel . ': ' . AlertNotifyGuard::SKIPPED_CIRCUIT;

                continue;
            }

            $result = $this->notifier->send($channel, (string) ($rule['channel_target'] ?? ''), $title, $body, $context);
            // 凭据未配置 / 渠道非法没有真的发出请求，不算渠道故障，不记熔断。
            if (!in_array($result['reason'], ['not_configured', 'channel_invalid'], true)) {
                $this->guard->recordChannel($channel, $result['ok']);
            }
            if ($result['ok']) {
                $out['sent'][] = $channel;
            } else {
                $out['failed'][] = $channel . ': ' . $result['reason'];
            }
        }
        $this->guard->finishEvent(!$isRecover, $out['sent'] !== [], $this->guard->nowMs() - $startedMs);

        return $out;
    }

    /**
     * 按渠道名直接测试全局渠道配置（v10 `Monitor::rule_test()`，`Monitor.php:541-575`）：不需要先有规则。先清掉该渠道的熔断与本轮计数
     * （站长正是要靠测试确认「修好了没有」），再用一条假事件走与真实告警相同的投递路径（每小时预算同样适用，同 v10）。
     *
     * @return array{ok: bool, sent: list<string>, failed: list<string>, skipped: list<string>}
     */
    public function testChannel(AlertChannel $channel, int $now): array
    {
        $this->guard->resetCircuit($channel->value);
        $this->guard->beginRun();

        $event = [
            'metric'    => 'sys.cpu.pct',
            'severity'  => 2,
            'value'     => 88.8,
            'threshold' => 85,
            'summary'   => (string) lang('alert.test_push_summary'),
            'start_ts'  => $now,
            'end_ts'    => 0,
        ];
        $rule = ['name' => (string) lang('alert.test_push_rule'), 'comparator' => 'gt', 'channels' => $channel->value, 'channel_target' => ''];

        $result = $this->notify($event, $rule, false, $now);

        return ['ok' => $result['sent'] !== []] + $result;
    }

    /**
     * v10 `AlertNotifier::parseChannels()`：逗号分隔，小写、去空、去重，只保留合法渠道。
     *
     * @return list<string>
     */
    public static function parseChannels(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $one) {
            $one = strtolower(trim($one));
            if ($one !== '' && AlertChannel::tryFrom($one) !== null && !in_array($one, $out, true)) {
                $out[] = $one;
            }
        }

        return $out;
    }

    /**
     * v10 `event_notify_result`（`AlertEngine::recordDelivery()`，:430-455）：`sent:a/b | failed:c: 原因 | skipped:原因`，截到 500 字。
     *
     * @param array{sent: list<string>, failed: list<string>, skipped: list<string>} $delivery
     */
    public static function resultText(array $delivery): string
    {
        $parts = [];
        if ($delivery['sent'] !== []) {
            $parts[] = 'sent:' . implode('/', $delivery['sent']);
        }
        if ($delivery['failed'] !== []) {
            $parts[] = 'failed:' . implode('/', $delivery['failed']);
        }
        if ($delivery['skipped'] !== []) {
            $parts[] = 'skipped:' . implode('/', $delivery['skipped']);
        }

        return mb_substr(implode(' | ', $parts), 0, 500);
    }

    /**
     * v10 `renderTitle()`：`[严重度 | 已恢复] 规则名 - 站点名`。
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $rule
     */
    public function renderTitle(array $event, array $rule, bool $isRecover): string
    {
        $tag  = $isRecover ? (string) lang('alert.recovered') : self::severityLabel((int) ($event['severity'] ?? 2));
        $site = (string) ($this->configService->get('site')['name'] ?? '');

        return '[' . $tag . '] ' . (string) ($rule['name'] ?? '') . ($site !== '' ? ' - ' . $site : '');
    }

    /**
     * v10 `renderBody()`：指标、当前值、阈值（带比较符）、开始时间；恢复时另加恢复时间与持续时长；最后是摘要。
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $rule
     */
    public static function renderBody(array $event, array $rule, bool $isRecover, int $now): string
    {
        $start   = (int) ($event['start_ts'] ?? 0);
        $lines   = [];
        $lines[] = lang('alert.f_metric') . ': ' . (string) ($event['metric'] ?? '');
        $lines[] = lang('alert.current_value') . ': ' . self::num($event['value'] ?? 0);
        $lines[] = lang('alert.f_threshold') . ': ' . self::opLabel((string) ($rule['comparator'] ?? 'gt')) . ' ' . self::num($event['threshold'] ?? 0);
        $lines[] = lang('alert.started_at') . ': ' . date('Y-m-d H:i:s', $start);
        if ($isRecover) {
            $end     = (int) ($event['end_ts'] ?? 0);
            $end     = $end > 0 ? $end : $now;
            $lines[] = lang('alert.recovered_at') . ': ' . date('Y-m-d H:i:s', $end);
            $lines[] = lang('alert.duration') . ': ' . self::humanDuration(max(0, $end - $start));
        }
        if ((string) ($event['summary'] ?? '') !== '') {
            $lines[] = (string) $event['summary'];
        }

        return implode("\n", $lines);
    }

    /**
     * v10 `renderContext()`：webhook 的 8 个结构化字段，`severity` 按 1/2/3 → info/warning/critical。
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $rule
     *
     * @return array{status: string, severity: string, rule: string, metric: string, value: float, threshold: float, start_ts: int, end_ts: int}
     */
    public static function renderContext(array $event, array $rule, bool $isRecover): array
    {
        return [
            'status'    => $isRecover ? 'resolved' : 'firing',
            'severity'  => self::severityKey((int) ($event['severity'] ?? 2)),
            'rule'      => (string) ($rule['name'] ?? ''),
            'metric'    => (string) ($event['metric'] ?? ''),
            'value'     => (float) ($event['value'] ?? 0),
            'threshold' => (float) ($event['threshold'] ?? 0),
            'start_ts'  => (int) ($event['start_ts'] ?? 0),
            'end_ts'    => (int) ($event['end_ts'] ?? 0),
        ];
    }

    public static function severityKey(int $severity): string
    {
        if ($severity >= 3) {
            return 'critical';
        }

        return $severity <= 1 ? 'info' : 'warning';
    }

    private static function severityLabel(int $severity): string
    {
        if ($severity >= 3) {
            return (string) lang('alert.sev_critical');
        }

        return (string) lang($severity <= 1 ? 'alert.sev_info' : 'alert.sev_warning');
    }

    private static function num(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    private static function opLabel(string $op): string
    {
        return ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op] ?? '>';
    }

    private static function humanDuration(int $sec): string
    {
        if ($sec < 60) {
            return $sec . 's';
        }
        $m = intdiv($sec, 60);
        if ($m < 60) {
            return $m . 'm';
        }

        return intdiv($m, 60) . 'h' . ($m % 60) . 'm';
    }
}
