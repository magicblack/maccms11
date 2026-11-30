<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 埋点自定义事件明细（阶段 16「AI 与数据分析」计划任务包 16A，取舍 5/7/8）。
 * `POST /api/events`（批量上报）只做形状校验、事件名/属性键白名单校验
 * （config scope `analytics`，见 `ConfigService::SCOPES['analytics']`）与
 * 限频，写入走异步缓冲（`config/buffer.php` 的 `stat_event` 缓冲名，
 * `app\common\buffer\flusher\StatEventFlusher`），逐条追加，与 `stat_pv`
 * 同一模型——member 编码全部维度、`count` 记出现次数，`created_at` 是
 * 事件发生时刻（编码进 member 的微秒时间戳），不是刷写时刻。
 *
 * `event_name` 落库前已经过白名单校验（不在白名单内的事件名请求阶段就
 * 422 拒绝，本表不可能出现白名单之外的值）。`properties` 是校验通过后的
 * 属性 JSON（键已按白名单过滤、整体字节数已校验不超过
 * `config.analytics.event_props_max_bytes`），原样落库，供将来人工排查/
 * 16B 聚合读取具体属性值。
 *
 * 保留期：`php think stat:prune`（本包新增），`ScheduleRegistry` 登记为
 * `stat_prune`（daily_at 05:30）。
 *
 * 索引：`session_id`（供按会话查询）、`event_name`+`created_at`（供按
 * 事件名+时间窗查询/聚合）、`created_at`（供 `stat:prune` 清理）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateStatEventTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_event', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '埋点自定义事件明细（阶段16A，异步缓冲写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '明细行 ID'])
            ->addColumn('session_id', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '所属会话 session_id'])
            ->addColumn('event_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '事件名，落库前已经过 config.analytics.events 白名单校验'])
            ->addColumn('properties', 'json', ['null' => true, 'default' => null, 'comment' => '事件属性，键已按 config.analytics.event_prop_keys 白名单过滤'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '事件发生时间（编码进缓冲 member 的时刻，不是刷写时刻）'])
            ->addIndex(['session_id'], ['name' => 'idx_session_id'])
            ->addIndex(['event_name', 'created_at'], ['name' => 'idx_event_name_created_at'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
