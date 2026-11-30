<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：分钟粒度指标表（v10 `mac_monitor_metric_min`，保留 `monitor.retain_min_days` 天）。列与 `metric_hour` 相同：
 * `metric:flush-minute` 每轮把最近已结束的 Valkey 分钟桶写进来，`metric:rollup` 汇总小时时顺带补齐该小时的 60 个分钟，
 * `metric:prune` 按保留天数清理。显式 `up()`/`down()`，表已存在/不存在时直接返回，重复执行不报错。
 */
final class CreateMetricMinuteTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('metric_minute')) {
            return;
        }

        $this->table('metric_minute', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '指标分钟粒度'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '行 ID'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标名，见 MetricsService::KNOWN_METRICS'])
            ->addColumn('tag', 'string', ['limit' => 191, 'null' => false, 'default' => '', 'comment' => '指标下的细分维度（路由/队列名/节点等），无细分维度为空字符串'])
            ->addColumn('bucket_start', 'datetime', ['null' => false, 'comment' => '分钟起始时刻，窗口为 [bucket_start, bucket_start+1分钟)'])
            ->addColumn('event_count', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内观测次数'])
            ->addColumn('sum_value', 'double', ['null' => true, 'default' => null, 'comment' => '耗时类/gauge 指标窗口内观测值总和，纯计数器为 NULL'])
            ->addColumn('max_value', 'double', ['null' => true, 'default' => null, 'comment' => 'gauge 类指标窗口内最大值，其余为 NULL'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['metric', 'tag', 'bucket_start'], ['name' => 'uk_metric_tag_bucket', 'unique' => true])
            ->addIndex(['bucket_start'], ['name' => 'idx_bucket_start'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('metric_minute')) {
            $this->table('metric_minute')->drop()->save();
        }
    }
}
