<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 指标分钟/小时/日表新增 `min_value`，小时/日表新增 `minute_count`（，照 v10 `mac_monitor_metric_hour` 的 `val_min`/`sample_cnt`，
 * `install.sql:2096-2108`）。
 *
 * - `min_value`：gauge 类指标窗口内最小值（分钟桶字段 `n`）；纯计数器与耗时类为 NULL（同 `max_value` 口径）。
 * - `minute_count`：该组在窗口里有数据的分钟数（v10 `sample_cnt`，`<60` 说明采样有漏跑），计数类的每分钟平均 = `event_count / minute_count`
 *   （v10 曲线小时粒度读的 `val_avg`）。列加入前汇总的旧行为 NULL。
 *
 * 可逆、幂等：逐表逐列 `hasColumn()` 判断，重复执行不报错。
 */
final class AddMinAndMinuteCountToMetricTables extends Migrator
{
    public function up(): void
    {
        foreach (['metric_minute', 'metric_hour', 'metric_day'] as $name) {
            $table = $this->table($name);
            if (!$table->hasColumn('min_value')) {
                $table->addColumn('min_value', 'double', ['null' => true, 'default' => null, 'after' => 'max_value', 'comment' => 'gauge 类指标窗口内最小值，纯计数器与耗时类为 NULL'])->update();
            }
        }
        foreach (['metric_hour', 'metric_day'] as $name) {
            $table = $this->table($name);
            if (!$table->hasColumn('minute_count')) {
                $table->addColumn('minute_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'after' => 'min_value', 'comment' => '窗口内有数据的分钟数（v10 sample_cnt），列加入前汇总的行为 NULL'])->update();
            }
        }
    }

    public function down(): void
    {
        foreach (['metric_hour', 'metric_day'] as $name) {
            $table = $this->table($name);
            if ($table->hasColumn('minute_count')) {
                $table->removeColumn('minute_count')->update();
            }
        }
        foreach (['metric_minute', 'metric_hour', 'metric_day'] as $name) {
            $table = $this->table($name);
            if ($table->hasColumn('min_value')) {
                $table->removeColumn('min_value')->update();
            }
        }
    }
}
