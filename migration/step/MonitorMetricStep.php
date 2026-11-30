<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\metric\MonitorMetricKeys;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\V10Tables;
use think\facade\Db;

/**
 * v10 监控时序 `mac_monitor_metric_min` → `metric_minute`、`mac_monitor_metric_hour` → `metric_hour`（，表结构见 v10
 * `install.sql:2078-2108`）。键名一一对应：v10 `指标|维度` 的 `|` 前是 `metric`、后是 `tag`（{@see MonitorMetricKeys::split()}）；
 * `stat_min`/`stat_hour`（UNIX 秒）转成本地时间 `bucket_start`。
 *
 * | v10 | v11 |
 * |---|---|
 * | 分钟 gauge（`metric_type=1`） | `event_count=1`，`sum_value=max_value=min_value=metric_value` |
 * | 分钟 counter（`metric_type=2`） | `event_count=round(metric_value)`，其余 NULL |
 * | 小时 gauge | `event_count=sample_cnt`，`sum_value=val_avg×sample_cnt`，`max/min=val_max/val_min`，`minute_count=sample_cnt` |
 * | 小时 counter | `event_count=round(val_sum)`，`minute_count=sample_cnt`；v11 计数类不存最值，`val_max/val_min` 不迁（曲线也不用） |
 *
 * 幂等：在 `(metric, tag, bucket_start)` 唯一键上覆盖写，重复执行结果不变。两张都是可选表（旧版 v10 没有），不存在时跳过；
 * 报告只给行数。`metric_day` 不从 v10 生成（v10 没有日表，v11 日表只供欢迎页趋势读 `host_*`）。
 */
final class MonitorMetricStep implements Step
{
    private const CHUNK = 2000;

    public function name(): string
    {
        return 'monitor_metric';
    }

    public function precheck(Report $report): void
    {
        foreach (['monitor_metric_min', 'monitor_metric_hour'] as $table) {
            if (!V10Tables::exists($table)) {
                continue;
            }
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $count = (int) $query->name($table)->count();
            if ($count > 0) {
                $report->info($this->name(), ReportCode::MONITOR_METRIC_MIGRATED, 'mac_' . $table, 0, "mac_{$table} {$count} 行，迁入监控时序");
            }
        }
    }

    public function run(Report $report): void
    {
        $now = date('Y-m-d H:i:s');
        if (V10Tables::exists('monitor_metric_min')) {
            $n = $this->copy('monitor_metric_min', 'stat_min', 'metric_minute', static function (array $row) use ($now): array {
                [$metric, $tag] = MonitorMetricKeys::split((string) $row['metric_key']);
                $value          = (float) $row['metric_value'];
                $gauge          = (int) $row['metric_type'] !== 2;

                return [
                    'metric'       => $metric,
                    'tag'          => $tag,
                    'bucket_start' => date('Y-m-d H:i:00', (int) $row['stat_min']),
                    'event_count'  => $gauge ? 1 : max(0, (int) round($value)),
                    'sum_value'    => $gauge ? $value : null,
                    'max_value'    => $gauge ? $value : null,
                    'min_value'    => $gauge ? $value : null,
                    'created_at'   => $now,
                ];
            });
            if ($n > 0) {
                $report->info($this->name(), ReportCode::MONITOR_METRIC_MIGRATED, 'mac_monitor_metric_min', 0, "mac_monitor_metric_min 迁入 {$n} 行");
            }
        }
        if (V10Tables::exists('monitor_metric_hour')) {
            $n = $this->copy('monitor_metric_hour', 'stat_hour', 'metric_hour', static function (array $row) use ($now): array {
                [$metric, $tag] = MonitorMetricKeys::split((string) $row['metric_key']);
                $samples        = (int) $row['sample_cnt'];
                $gauge          = (int) $row['metric_type'] !== 2;

                return [
                    'metric'       => $metric,
                    'tag'          => $tag,
                    'bucket_start' => date('Y-m-d H:00:00', (int) $row['stat_hour']),
                    'event_count'  => $gauge ? $samples : max(0, (int) round((float) $row['val_sum'])),
                    'sum_value'    => $gauge ? (float) $row['val_avg'] * $samples : null,
                    'max_value'    => $gauge ? (float) $row['val_max'] : null,
                    'min_value'    => $gauge ? (float) $row['val_min'] : null,
                    'minute_count' => $samples,
                    'computed_at'  => $now,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ];
            });
            if ($n > 0) {
                $report->info($this->name(), ReportCode::MONITOR_METRIC_MIGRATED, 'mac_monitor_metric_hour', 0, "mac_monitor_metric_hour 迁入 {$n} 行");
            }
        }
    }

    /**
     * 按 `(stat 列, metric_key)` 游标分块读源表、在唯一键上覆盖写目标表。
     *
     * @param callable(array<string, mixed>): array<string, mixed> $transform
     */
    private function copy(string $source, string $statColumn, string $target, callable $transform): int
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $written    = 0;
        $lastStat   = -1;
        $lastKey    = '';
        while (true) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $query->name($source)
                ->where(static function ($q) use ($statColumn, $lastStat, $lastKey): void {
                    $q->where($statColumn, '>', $lastStat)->whereOr(static function ($q2) use ($statColumn, $lastStat, $lastKey): void {
                        $q2->where($statColumn, '=', $lastStat)->where('metric_key', '>', $lastKey);
                    });
                })
                ->order($statColumn, 'asc')->order('metric_key', 'asc')
                ->limit(self::CHUNK)
                ->select()->toArray();
            if ($rows === []) {
                break;
            }
            $last     = $rows[array_key_last($rows)];
            $lastStat = (int) $last[$statColumn];
            $lastKey  = (string) $last['metric_key'];

            $insert = [];
            foreach ($rows as $row) {
                if (str_contains(MonitorMetricKeys::split((string) $row['metric_key'])[1], '|')) {
                    continue;
                }
                $insert[] = $transform($row);
            }
            if ($insert === []) {
                continue;
            }
            $columns = array_keys($insert[0]);
            $update  = array_values(array_diff($columns, ['metric', 'tag', 'bucket_start', 'created_at']));
            /** @var \think\db\Query $writer */
            $writer = Db::name($target);
            $writer->duplicate($update)->insertAll($insert);
            $written += count($insert);
        }

        return $written;
    }
}
