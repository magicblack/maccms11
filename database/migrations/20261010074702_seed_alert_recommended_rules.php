<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：出厂推荐告警规则，照 v10 `install.sql:2183-2240` 的 19 条种子（12 条 metric、7 条 analytics），默认全部停用
 * （v10：阈值高度依赖机器配置，强行默认启用只会制造噪音；后台「一键启用推荐规则」）。渠道照 v10 为 `notify`（站内信）。
 * v10 指标键 `sys.disk.used_pct|/` 的 `|` 前后拆成 `metric`/`tag`。
 *
 * 按名称判重后插入（`name` 无唯一键，后台允许重名），重复执行不新增；down 按名称删除（同
 * `20260924000803_seed_custom_schedule_task_failed_alert_rule`）。
 */
final class SeedAlertRecommendedRules extends Migrator
{
    /** 名称、数据源、指标、维度、聚合、窗口、比较、阈值、持续、严重度、静默、恢复、检测模式、检测参数 */
    private const ROWS = [
        ['CPU 持续高负载', 'metric', 'sys.cpu.pct', '', 'avg', 5, 'gt', 85, 5, 2, 30, 3, 'threshold', ''],
        ['内存即将耗尽', 'metric', 'sys.mem.used_pct', '', 'avg', 5, 'gt', 90, 5, 3, 30, 3, 'threshold', ''],
        ['磁盘即将写满', 'metric', 'sys.disk.used_pct', '/', 'last', 1, 'gt', 90, 1, 3, 60, 3, 'threshold', ''],
        ['5xx 错误突增', 'metric', 'http.5xx', '', 'sum', 5, 'gt', 20, 2, 3, 15, 3, 'threshold', ''],
        ['P95 延迟劣化', 'metric', 'http.lat', '', 'p95', 10, 'gt', 2000, 5, 2, 30, 3, 'threshold', ''],
        ['MySQL 连接数过高', 'metric', 'db.threads_connected', '', 'max', 5, 'gt', 100, 3, 2, 30, 3, 'threshold', ''],
        ['慢查询激增', 'metric', 'db.slow_queries', '', 'sum', 10, 'gt', 50, 5, 2, 30, 3, 'threshold', ''],
        ['PHP-FPM 队列积压', 'metric', 'php.fpm.queue', '', 'max', 5, 'gt', 20, 3, 2, 30, 3, 'threshold', ''],
        ['CC 攻击嫌疑', 'metric', 'sec.cc_max_hits', '', 'max', 3, 'gt', 500, 0, 3, 15, 3, 'threshold', ''],
        ['扫描器活动', 'metric', 'sec.scan_hits', '', 'sum', 10, 'gt', 50, 0, 2, 60, 3, 'threshold', ''],
        ['高危 IP 增多', 'metric', 'sec.abnormal_ip_high', '', 'max', 5, 'gt', 5, 2, 2, 30, 3, 'threshold', ''],
        ['4xx 错误突增', 'metric', 'http.4xx', '', 'sum', 5, 'gt', 500, 2, 2, 30, 3, 'threshold', ''],
        ['订单掉零', 'analytics', 'analytics.order_cnt', '', 'last', 60, 'lt', 0, 0, 3, 120, 60, 'zerodrop', '{"baseline_days":14,"min_sample":7,"min_abs":3}'],
        ['充值金额掉零', 'analytics', 'analytics.recharge_amount', '', 'last', 1440, 'lt', 0, 0, 3, 720, 720, 'zerodrop', '{"baseline_days":14,"min_sample":7,"min_abs":10}'],
        ['订单量异常下滑', 'analytics', 'analytics.order_cnt', '', 'last', 60, 'lt', 0, 0, 2, 120, 60, 'zscore', '{"k":3,"baseline_days":14,"min_sample":7,"min_abs":3}'],
        ['PV 异常暴跌', 'analytics', 'analytics.pv', '', 'last', 60, 'lt', 0, 0, 2, 120, 60, 'zscore', '{"k":3,"baseline_days":14,"min_sample":7,"min_abs":50}'],
        ['PV 异常暴涨', 'analytics', 'analytics.pv', '', 'last', 60, 'gt', 0, 0, 1, 120, 60, 'zscore', '{"k":4,"baseline_days":14,"min_sample":7,"min_abs":50}'],
        ['UV 异常暴跌', 'analytics', 'analytics.uv', '', 'last', 60, 'lt', 0, 0, 2, 120, 60, 'zscore', '{"k":3,"baseline_days":14,"min_sample":7,"min_abs":30}'],
        ['跳出率飙升', 'analytics', 'analytics.bounce_rate', '', 'last', 1440, 'gt', 0, 0, 2, 720, 720, 'zscore', '{"k":3,"baseline_days":14,"min_sample":7,"min_abs":10}'],
    ];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (self::ROWS as [$name, $source, $metric, $tag, $aggregate, $window, $comparator, $threshold, $for, $severity, $silence, $recover, $mode, $param]) {
            if ($this->fetchRow("SELECT `id` FROM `alert_rule` WHERE `name` = '" . addslashes($name) . "'") !== false) {
                continue;
            }
            $this->table('alert_rule')->insert([
                'name'            => $name,
                'enabled'         => 0,
                'source'          => $source,
                'metric'          => $metric,
                'tag'             => $tag,
                'aggregate'       => $aggregate,
                'window_minutes'  => $window,
                'comparator'      => $comparator,
                'threshold'       => $threshold,
                'for_minutes'     => $for,
                'severity'        => $severity,
                'silence_minutes' => $silence,
                'recover_minutes' => $recover,
                'channels'        => 'notify',
                'channel_target'  => '',
                'detect_mode'     => $mode,
                'detect_param'    => $param,
                'created_at'      => $now,
                'updated_at'      => $now,
            ])->saveData();
        }
    }

    public function down(): void
    {
        $names = implode(', ', array_map(static fn (array $row): string => "'" . addslashes($row[0]) . "'", self::ROWS));
        $this->execute('DELETE FROM `alert_rule` WHERE `name` IN (' . $names . ')');
    }
}
