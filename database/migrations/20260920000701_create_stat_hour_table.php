<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 小时粒度聚合表（阶段 16「AI 与数据分析」计划任务包 16B，取舍 6：
 * 「聚合一律预计算，后台只读聚合表」）。由 `php think stat:rollup
 * --granularity=hour [--at=]` 写入，一行代表一个自然小时窗口
 * `[bucket_start, bucket_start + 1 hour)`，数据源是 16A 交付的
 * `stat_session`/`stat_pv`/`stat_event` 三张明细表。
 *
 * 字段口径（精确定义见 `docs/contracts/admin-analytics.md`）：
 * - `pv_count`：窗口内 `stat_pv` 行数。
 * - `session_count`：`started_at` 落在窗口内的 `stat_session` 行数
 *   （会话计入其"首次触达所在"的窗口，不按 `ended_at` 重复计入）。
 * - `uv_count`：上述会话集合里 `(ip_truncated, device_category)` 去重
 *   后的组合数——**近似访客数，不是精确的人**（16A 的 `stat_session`
 *   按取舍 8 不落任何用户标识列，`ip_truncated` 本身已是粗粒度网段，
 *   同一网段/同一设备类别的不同真实访客会被合并计数）。
 * - `bounce_session_count`：上述会话集合里，其 `session_id` 在
 *   `stat_pv`（不限时间窗口，看会话整个生命周期）里恰好只出现 1 次的
 *   会话数（经典"单页会话"跳出定义）；纯事件、0 次 PV 的会话不计入
 *   分子，但计入分母 `session_count`。跳出率 = `bounce_session_count`
 *   / `session_count`，**不落库存储**，由读端按需现算，避免与原始
 *   计数产生精度不一致的两份真相。
 * - `event_counts`：窗口内 `stat_event` 按 `event_name` 分组计数的
 *   JSON 映射（`{"事件名": 次数}`），只包含窗口内真实出现过的事件名
 *   （不预填当前白名单里存在但该窗口没有数据的事件名为 0）。
 *
 * **幂等**：`stat:rollup` 对同一 `bucket_start` 采用「同一事务内先删
 * 该行再插入」（`StatRollupService::rollupHour()`），`uk_bucket_start`
 * 唯一键是这个幂等设计的基础——没有它，事务内的 DELETE 无法精确定位
 * "这一个小时"该覆盖哪一行。
 *
 * 索引：`bucket_start` 唯一（幂等基础，同时服务时间范围查询）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateStatHourTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_hour', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '小时粒度聚合（阶段16B，由 stat:rollup --granularity=hour 预计算写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('bucket_start', 'datetime', ['null' => false, 'comment' => '窗口起始时刻（整点），窗口为 [bucket_start, bucket_start+1小时)'])
            ->addColumn('pv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内 PV 数'])
            ->addColumn('uv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内近似 UV 数（按 ip_truncated+device_category 去重）'])
            ->addColumn('session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '窗口内新起会话数（按 started_at 落在窗口内计）'])
            ->addColumn('bounce_session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '上述会话中只有 0-1 次 PV 的会话数，跳出率=此列/session_count，不落库存储'])
            ->addColumn('event_counts', 'json', ['null' => true, 'default' => null, 'comment' => '窗口内按事件名分组计数的 JSON 映射，仅含真实出现过的事件名'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 stat:rollup 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['bucket_start'], ['name' => 'uk_bucket_start', 'unique' => true])
            ->create();
    }
}
