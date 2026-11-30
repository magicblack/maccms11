<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\enum\AlertChannel;
use app\common\enum\AlertComparator;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 告警规则 CRUD（阶段 17C 起； 照 v10 `application/admin/controller/Monitor.php:369-535` 的 `rule_save`/`rule_del`/
 * `rule_field`/`rule_enable_recommended` 改写）。字段与 v10 `mac_monitor_alert_rule` 一一对应：
 *
 * | v10 | v11 |
 * |---|---|
 * | `rule_status`/`rule_source`/`rule_metric`/`rule_agg`/`rule_window_min`/`rule_op`/`rule_threshold` | `enabled`/`source`/`metric`+`tag`/`aggregate`/`window_minutes`/`comparator`/`threshold` |
 * | `rule_for_min`/`rule_severity`/`rule_silence_min`/`rule_recover_min` | `for_minutes`/`severity`/`silence_minutes`/`recover_minutes` |
 * | `rule_channels`（逗号分隔）/`rule_detect_mode`/`rule_detect_param` | `channels`（接口里是数组）/`detect_mode`/`detect_param` |
 *
 * **指标**（`source=metric`）分两类，各有合法的聚合方式：
 * - v11 原生指标（{@see nativeMetrics()}：`MetricsService::KNOWN_METRICS` 去掉 {@see EXCLUDED_METRICS}）：`count`/`sum`，耗时类指标
 *   （`MetricsService::DURATION_METRICS`）必须且只能配 `sum`（阶段 18I 的既有约束，两个方向都拒绝）；
 * - 其它一律按 v10 指标键处理（v10 只做字符集校验 `^[A-Za-z0-9_.\-|/]{1,64}$`，`Monitor.php:420-424`）：v10 六种聚合 `avg|max|min|sum|last|p95`。
 *   `metric` 里带 `|` 时拆成 `metric`/`tag`（v10 `sys.disk.used_pct|/`）。
 * `source=analytics`：指标须在 {@see AlertAnalyticsAnomaly} 支持的清单里，检测模式 `zscore|zerodrop|yoy|mom`（默认 `zscore`），
 * `for_minutes` 强制 0（v10：每小时评估一次的规则，「持续 N 分钟」没有意义）；metric 规则的检测模式恒为 `threshold`、`detect_param` 恒空。
 *
 * `detect_param` 非空时必须是 JSON 对象（v10 同样拒绝：站长以为调了阈值其实没生效，比报错更糟）。数值越界、未知键、`null` 值一律 422
 * （v10 夹取到合法范围，v11 只对非法输入更严格，#2 第一节第 4 条）。本次新选上的站内信 / 外部渠道凭据未配置时保存 422
 * 。
 *
 * 运行期状态列（`pending_since`/`pending_last_hit`/`recover_since`/`last_value`/`last_evaluated_at`）只由 {@see AlertEvaluateService} 写。
 */
final class AlertRuleService
{
    use ConcernsStrictIntegers;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /** @var array<int, string> */
    private const ALLOWED_KEYS = [
        'name', 'enabled', 'source', 'metric', 'tag', 'aggregate', 'window_minutes', 'comparator', 'threshold',
        'for_minutes', 'severity', 'silence_minutes', 'recover_minutes', 'channels', 'channel_target', 'detect_mode', 'detect_param',
    ];

    /** 新建时必须显式提交的字段。 */
    private const REQUIRED_ON_CREATE = ['name', 'metric'];

    /** v11 原生指标可用的聚合方式。 */
    private const NATIVE_AGGREGATES = ['count', 'sum'];

    /** v10 `rule_save` 的指标键字符集（`Monitor.php:420`）。 */
    private const V10_METRIC_PATTERN = '#^[A-Za-z0-9_.\-|/]{1,64}$#';

    /**
     * 不能选作告警指标的 v11 原生指标：`plugin_hook_duration`（阶段 18A，耗时类，未放开）、`http_slow`、
     * 以及 v11 自己的主机/容器 gauge。
     *
     * @var array<int, string>
     */
    private const EXCLUDED_METRICS = [
        MetricsService::METRIC_PLUGIN_HOOK_DURATION,
        MetricsService::METRIC_HTTP_SLOW,
        MetricsService::METRIC_HOST_CPU_PERCENT,
        MetricsService::METRIC_HOST_MEM_PERCENT,
        MetricsService::METRIC_HOST_DISK_PERCENT,
        MetricsService::METRIC_MYSQL_THREADS_RUNNING,
        MetricsService::METRIC_MYSQL_QPS,
        MetricsService::METRIC_VALKEY_USED_MEMORY_PERCENT,
    ];

    public const MAX_WINDOW_MINUTES = 1440;
    public const MAX_MINUTES        = 1440;
    public const MAX_ABS_THRESHOLD  = 99_999_999_999_999;

    /**
     * 列表（v10 `rule()`：启用的在前，同状态按 id 升序）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('alert_rule')->order('enabled', 'desc')->order('id', 'asc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $attributes               = $this->buildAttributes($data, null);
        $attributes['created_at'] = date('Y-m-d H:i:s');
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        $id = Db::name('alert_rule')->insertGetId($attributes);

        return $this->findOrFail((int) $id);
    }

    /**
     * v10 `rule_save` 编辑分支只改规则字段，不碰评估状态与已有事件。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing = Db::name('alert_rule')->where('id', $id)->find();
        if ($existing === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $attributes               = $this->buildAttributes($data, $existing);
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        Db::name('alert_rule')->where('id', $id)->update($attributes);

        return $this->findOrFail($id);
    }

    /**
     * v10 `rule_del()`（:495-509）：同时删掉它的活跃事件，否则会留下永远无法恢复的僵尸告警；已结束的历史保留（带规则名快照）。
     */
    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::transaction(static function () use ($id): void {
            Db::name('alert_event')->where('alert_rule_id', $id)->where('end_ts', 0)->delete();
            Db::name('alert_rule')->where('id', $id)->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function updateStatus(int $id, mixed $enabled): array
    {
        $this->findOrFail($id);

        $enabled = $this->assertEnumInt($enabled, [0, 1]);

        Db::name('alert_rule')->where('id', $id)->update([
            'enabled'    => $enabled,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->findOrFail($id);
    }

    /**
     * v10 `rule_enable_recommended()`（:528-535）：启用全部停用的 `metric` 规则，`analytics` 规则不动。返回启用条数。
     */
    public function enableRecommended(): int
    {
        return Db::name('alert_rule')->where('enabled', 0)->where('source', 'metric')->update([
            'enabled'    => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function findOrFail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('alert_rule')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * 可选作告警指标的 v11 原生指标。
     *
     * @return array<int, string>
     */
    public static function nativeMetrics(): array
    {
        return array_values(array_diff(MetricsService::KNOWN_METRICS, self::EXCLUDED_METRICS));
    }

    /**
     * `$existing` 为 `null`（新建）时未提交的键落到 v10 新建表单的默认值（`Monitor.php:390-395`）；编辑时未提交的键沿用库里原值。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, ?array $existing): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true) || $data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if ($existing === null) {
            foreach (self::REQUIRED_ON_CREATE as $key) {
                if (!array_key_exists($key, $data)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        $name = $this->assertText($this->field($data, $existing, 'name', ''), 100);
        if ($name === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $source = $this->field($data, $existing, 'source', 'metric');
        if (!in_array($source, AlertEvaluateService::SOURCES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $metric = $this->field($data, $existing, 'metric', '');
        $tag    = $this->assertText($this->field($data, $existing, 'tag', ''), 191);
        if (str_contains($metric, '|')) {
            if (array_key_exists('tag', $data) && $tag !== '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            [$metric, $tag] = explode('|', $metric, 2);
        }

        $aggregate = $this->field($data, $existing, 'aggregate', $source === 'metric' && in_array($metric, self::nativeMetrics(), true) ? 'count' : 'avg');
        if ($source === 'analytics') {
            if (!AlertAnalyticsAnomaly::isSupported($metric)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $aggregate = 'last';
        } elseif (in_array($metric, self::nativeMetrics(), true)) {
            if (!in_array($aggregate, self::NATIVE_AGGREGATES, true)
                || in_array($metric, MetricsService::DURATION_METRICS, true) !== ($aggregate === 'sum')) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        } elseif (in_array($metric, self::EXCLUDED_METRICS, true)
            || preg_match(self::V10_METRIC_PATTERN, $tag !== '' ? $metric . '|' . $tag : $metric) !== 1
            || !in_array($aggregate, AlertMetricSource::V10_AGGREGATES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $comparator = $this->field($data, $existing, 'comparator', 'gt');
        if (!in_array($comparator, AlertComparator::values(), true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $threshold = $this->fieldRaw($data, $existing, 'threshold', 0);
        if (!is_int($threshold) && !is_float($threshold) && !(is_string($threshold) && is_numeric($threshold))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $threshold = (float) $threshold;
        if (!is_finite($threshold) || abs($threshold) > self::MAX_ABS_THRESHOLD) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $windowMinutes  = $this->assertRangeUint($this->fieldRaw($data, $existing, 'window_minutes', 5), 1, self::MAX_WINDOW_MINUTES);
        $forMinutes     = $this->assertRangeUint($this->fieldRaw($data, $existing, 'for_minutes', 3), 0, self::MAX_MINUTES);
        $severity       = $this->assertRangeUint($this->fieldRaw($data, $existing, 'severity', 2), 1, 3);
        $silenceMinutes = $this->assertRangeUint($this->fieldRaw($data, $existing, 'silence_minutes', 30), 0, self::MAX_MINUTES);
        $recoverMinutes = $this->assertRangeUint($this->fieldRaw($data, $existing, 'recover_minutes', 3), 0, self::MAX_MINUTES);

        $channels = $this->assertChannels($data, $existing);

        $channelTarget = $this->assertText($this->field($data, $existing, 'channel_target', ''), 255);
        if (in_array(AlertChannel::Mail->value, $channels, true)) {
            // ：留空时照 v10 发给 monitor.alert_emails / site.email，两处都没有收件人时 422。
            $mailChanged = array_key_exists('channel_target', $data)
                || ($existing === null || !in_array(AlertChannel::Mail->value, AlertDispatcher::parseChannels((string) $existing['channels']), true));
            if ($channelTarget === '') {
                if ($mailChanged && $this->alertMailRecipients() === []) {
                    throw new ApiException(ErrorCode::ValidationFailed, (string) lang('alert.mail_recipient_missing'));
                }
            } elseif (filter_var($channelTarget, FILTER_VALIDATE_EMAIL) === false) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        } elseif ($channelTarget !== '') {
            // 外部渠道的凭据是 `config.monitor` 的全局配置，`channel_target` 只给 mail 用。
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // 本次新选上的站内信 / 外部渠道要先配好凭据；未改动的既有渠道与缺省渠道不查——v10 保存时不查，
        // 只改阈值之类的编辑（例如出厂推荐规则的 notify 渠道）不能因为凭据没配就 422。
        $previous = $existing !== null ? AlertDispatcher::parseChannels((string) $existing['channels']) : [];
        foreach (array_key_exists('channels', $data) ? array_diff($channels, $previous) : [] as $channel) {
            $case = AlertChannel::from($channel);
            if ($case->usesGlobalTarget()) {
                $this->assertExternalChannelConfigured($case);
            }
        }

        $detectMode  = 'threshold';
        $detectParam = '';
        if ($source === 'analytics') {
            $forMinutes = 0;
            $detectMode = $this->field($data, $existing, 'detect_mode', 'zscore');
            if (!in_array($detectMode, AlertAnalyticsAnomaly::DETECT_MODES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $detectParam = trim($this->field($data, $existing, 'detect_param', ''));
            if ($detectParam !== '' && (mb_strlen($detectParam) > 500 || !is_array(json_decode($detectParam, true)))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $enabled = $this->assertEnumInt($this->fieldRaw($data, $existing, 'enabled', 1), [0, 1]);

        return [
            'name'            => $name,
            'enabled'         => $enabled,
            'source'          => $source,
            'metric'          => $metric,
            'tag'             => $tag,
            'aggregate'       => $aggregate,
            'window_minutes'  => $windowMinutes,
            'comparator'      => $comparator,
            'threshold'       => $threshold,
            'for_minutes'     => $forMinutes,
            'severity'        => $severity,
            'silence_minutes' => $silenceMinutes,
            'recover_minutes' => $recoverMinutes,
            'channels'        => implode(',', $channels),
            'channel_target'  => $channelTarget,
            'detect_mode'     => $detectMode,
            'detect_param'    => $detectParam,
        ];
    }

    /**
     * `channels`：渠道名数组，可以为空（v10 允许不选渠道，事件照常记录、不外发）；不认识的渠道 422，重复的去重。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return list<string>
     */
    private function assertChannels(array $data, ?array $existing): array
    {
        if (!array_key_exists('channels', $data)) {
            return $existing !== null ? AlertDispatcher::parseChannels((string) $existing['channels']) : [AlertChannel::Notify->value];
        }
        if (!is_array($data['channels']) || !array_is_list($data['channels'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $out = [];
        foreach ($data['channels'] as $channel) {
            if (!is_string($channel) || AlertChannel::tryFrom($channel) === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!in_array($channel, $out, true)) {
                $out[] = $channel;
            }
        }

        return $out;
    }

    /**
     * 字符串字段：提交了就必须是字符串。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function field(array $data, ?array $existing, string $key, string $default): string
    {
        $value = $this->fieldRaw($data, $existing, $key, $default);
        if (!is_string($value) && !(array_key_exists($key, $data) === false && is_scalar($value))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (string) $value;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function fieldRaw(array $data, ?array $existing, string $key, mixed $default): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        return $existing[$key] ?? $default;
    }

    private function assertText(string $value, int $maxLength): string
    {
        $value = trim($value);
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertRangeUint(mixed $value, int $min, int $max): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $intValue = (int) $value;
        if ($intValue < $min || $intValue > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $intValue;
    }

    /**
     * @param array<int, int> $allowed
     */
    private function assertEnumInt(mixed $value, array $allowed): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $intValue = (int) $value;
        if (!in_array($intValue, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $intValue;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'                => (int) $row['id'],
            'name'              => (string) $row['name'],
            'enabled'           => (int) $row['enabled'],
            'source'            => (string) $row['source'],
            'metric'            => (string) $row['metric'],
            'tag'               => (string) $row['tag'],
            'aggregate'         => (string) $row['aggregate'],
            'window_minutes'    => (int) $row['window_minutes'],
            'comparator'        => (string) $row['comparator'],
            'threshold'         => (float) $row['threshold'],
            'for_minutes'       => (int) $row['for_minutes'],
            'severity'          => (int) $row['severity'],
            'silence_minutes'   => (int) $row['silence_minutes'],
            'recover_minutes'   => (int) $row['recover_minutes'],
            'channels'          => AlertDispatcher::parseChannels((string) $row['channels']),
            'channel_target'    => (string) $row['channel_target'],
            'detect_mode'       => (string) $row['detect_mode'],
            'detect_param'      => (string) $row['detect_param'],
            'last_value'        => $row['last_value'] !== null ? (float) $row['last_value'] : null,
            'last_evaluated_at' => $row['last_evaluated_at'],
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'],
        ];
    }

    /**
     * mail 渠道规则没填收件人时的实际收件人。
     *
     * @return list<string>
     */
    private function alertMailRecipients(): array
    {
        return AlertNotifier::splitList((string) $this->configService->get('monitor')['alert_emails'], (string) $this->configService->get('site')['email']);
    }

    /**
     * @throws ApiException validation_failed（`message` 只写缺哪个配置键，不含任何值）
     */
    private function assertExternalChannelConfigured(AlertChannel $channel): void
    {
        $monitor = $this->configService->get('monitor');

        foreach ($channel->requiredConfigKeys() as $key) {
            if (trim((string) ($monitor[$key] ?? '')) === '') {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('alert.channel_config_missing', ['channel' => $channel->value, 'key' => $key]));
            }
        }
    }
}
