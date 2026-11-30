<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 指标小时/日聚合表新增 `max_value`。
 *
 * gauge 类指标（`host_cpu_percent` 等，见 `MetricsService::GAUGE_METRICS`）是瞬时值，曲线既要均值也要峰值：
 * 分钟桶新增字段 `m`（最大值），`metric:rollup` 小时汇总取分钟桶最大值的最大、日汇总取小时最大值的最大。
 * 纯计数与耗时类指标没有最大值概念，该列为 NULL（与 `sum_value` 对纯计数器为 NULL 同一口径）。
 *
 * 可逆、幂等：`up()` 逐表逐列用 `hasColumn()` 判断，重复执行不报错；`down()` 同样先判断再删。
 */
final class AddMaxValueToMetricTables extends Migrator
{
    private const TABLES = ['metric_hour', 'metric_day'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            $table = $this->table($name);
            if (!$table->hasColumn('max_value')) {
                $table->addColumn('max_value', 'double', ['null' => true, 'default' => null, 'after' => 'sum_value', 'comment' => 'gauge 类指标窗口内最大值，纯计数器与耗时类为 NULL'])->update();
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            $table = $this->table($name);
            if ($table->hasColumn('max_value')) {
                $table->removeColumn('max_value')->update();
            }
        }
    }
}
