<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 日粒度聚合表（阶段 16「AI 与数据分析」计划任务包 16B，取舍 6/7）。
 * 由 `php think stat:rollup --granularity=day [--at=]` 写入，一行代表
 * 一个自然日窗口 `[bucket_date 00:00:00, bucket_date+1天 00:00:00)`。
 * 字段口径与 `stat_hour` 完全一致（见该迁移类文档），只是窗口从「小时」
 * 换成「天」，此处不重复。
 *
 * **与 `stat_prune`（05:30）的先后顺序**：day 粒度 rollup 必须在
 * `stat_prune` 清理明细**之前**跑完，否则当天/前一天的明细已被清掉，
 * 聚合不出正确结果——`ScheduleRegistry` 登记 `stat_rollup_day` 为
 * `daily_at 00:05`（凌晨刚过 0 点即跑，远早于 `stat_prune` 的
 * `05:30`），见该注册表条目注释与
 * `docs/contracts/admin-analytics.md`「scheduler 时刻与顺序」一节的
 * 完整论证。
 *
 * 索引：`bucket_date` 唯一（幂等基础，同时服务时间范围查询）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateStatDayTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_day', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '日粒度聚合（阶段16B，由 stat:rollup --granularity=day 预计算写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '窗口起始日期，窗口为 [bucket_date 00:00:00, bucket_date+1天 00:00:00)'])
            ->addColumn('pv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内 PV 数'])
            ->addColumn('uv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内近似 UV 数（按 ip_truncated+device_category 去重）'])
            ->addColumn('session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内新起会话数（按 started_at 落在窗口内计）'])
            ->addColumn('bounce_session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '上述会话中只有 0-1 次 PV 的会话数，跳出率=此列/session_count，不落库存储'])
            ->addColumn('event_counts', 'json', ['null' => true, 'default' => null, 'comment' => '窗口内按事件名分组计数的 JSON 映射，仅含真实出现过的事件名'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 stat:rollup 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['bucket_date'], ['name' => 'uk_bucket_date', 'unique' => true])
            ->create();
    }
}
