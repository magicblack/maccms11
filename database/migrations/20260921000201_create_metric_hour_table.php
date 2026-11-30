<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 指标小时粒度聚合表（阶段 17「监控与安全」计划任务包 17B，取舍 3）。
 * 由 `php think metric:rollup` 写入，一行代表某个 `metric`+`tag` 组合在
 * `[bucket_start, bucket_start + 1 hour)` 这个窗口内的观测汇总，数据源是
 * `app\common\service\metric\MetricsService` 写入 Valkey 的分钟桶。
 *
 * 字段口径：
 * - `metric`：指标名（如 `http_request`），取值见
 *   `MetricsService::KNOWN_METRICS`。
 * - `tag`：指标下的细分维度（路由、队列名等），无细分维度时为空字符串，
 *   不是 NULL——NULL 无法进唯一索引的等值比较语义，空字符串可以。
 * - `event_count`：窗口内观测次数（计数器指标即"发生次数"，直方图指标
 *   即"观测次数"）。
 * - `sum_value`：直方图类指标（如队列处理耗时）窗口内观测值总和，
 *   单位毫秒；纯计数器指标该列为 NULL（`event_count` 本身就是全部信息，
 *   不需要再算一个恒为 0 的总和）。均值 = `sum_value`/`event_count`，
 *   由读端按需现算，不落库存储。
 *
 * **幂等**：`metric:rollup` 对同一 `(metric, tag, bucket_start)` 采用
 * 「同一事务内先删该行再插入」（同 `stat_hour`/`stat_day` 既定写法），
 * `uk_metric_tag_bucket` 唯一键是这个幂等设计的基础。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateMetricHourTable extends Migrator
{
    public function change(): void
    {
        $this->table('metric_hour', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '指标小时粒度聚合（阶段17B，由 metric:rollup 预计算写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标名，见 MetricsService::KNOWN_METRICS'])
            ->addColumn('tag', 'string', ['limit' => 191, 'null' => false, 'default' => '', 'comment' => '指标下的细分维度（路由/队列名等），无细分维度为空字符串'])
            ->addColumn('bucket_start', 'datetime', ['null' => false, 'comment' => '窗口起始时刻（整点），窗口为 [bucket_start, bucket_start+1小时)'])
            ->addColumn('event_count', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内观测次数'])
            ->addColumn('sum_value', 'double', ['null' => true, 'default' => null, 'comment' => '直方图类指标窗口内观测值总和（毫秒），纯计数器为 NULL'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 metric:rollup 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['metric', 'tag', 'bucket_start'], ['name' => 'uk_metric_tag_bucket', 'unique' => true])
            ->create();
    }
}
