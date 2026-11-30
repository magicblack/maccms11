<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 指标日粒度聚合表（阶段 17「监控与安全」计划任务包 17B，取舍 3）。
 * 由 `php think metric:rollup` 写入，字段口径与 `metric_hour` 完全一致
 * （见该迁移类文档），只是窗口从「小时」换成「天」，一行代表某个
 * `metric`+`tag` 组合在 `[bucket_date 00:00:00, bucket_date+1天
 * 00:00:00)` 这个窗口内的观测汇总，数据源是 `metric_hour`（对当天已有
 * 的小时行求和），不是重新读 Valkey 分钟桶。
 *
 * **不清理**：`metric:prune` 只清理 `metric_hour`（明细粒度），
 * `metric_day` 长期保留（同 `stat_day` 既定口径：聚合结果长期保留，
 * 见  取舍 7）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateMetricDayTable extends Migrator
{
    public function change(): void
    {
        $this->table('metric_day', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '指标日粒度聚合（阶段17B，由 metric:rollup 预计算写入，长期保留不清理）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标名，见 MetricsService::KNOWN_METRICS'])
            ->addColumn('tag', 'string', ['limit' => 191, 'null' => false, 'default' => '', 'comment' => '指标下的细分维度（路由/队列名等），无细分维度为空字符串'])
            ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '窗口起始日期，窗口为 [bucket_date 00:00:00, bucket_date+1天 00:00:00)'])
            ->addColumn('event_count', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内观测次数'])
            ->addColumn('sum_value', 'double', ['null' => true, 'default' => null, 'comment' => '直方图类指标窗口内观测值总和（毫秒），纯计数器为 NULL'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 metric:rollup 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['metric', 'tag', 'bucket_date'], ['name' => 'uk_metric_tag_bucket_date', 'unique' => true])
            ->create();
    }
}
