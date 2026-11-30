<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 埋点页面浏览明细（阶段 16「AI 与数据分析」计划任务包 16A，取舍 5/7/8）。
 * `POST /api/pv` 只做形状校验与限频，写入走异步缓冲（`config/buffer.php`
 * 的 `stat_pv` 缓冲名，`app\common\buffer\flusher\StatPvFlusher`），逐条
 * 追加，与 `search_query_log`/`open_app_log`/`payment_callback_log` 同一
 * 模型——member 编码全部维度、`count` 记出现次数，刷写时按次数展开成对应
 * 行数 `insertAll()`，`created_at` 是事件发生时刻（编码进 member 的
 * 微秒时间戳，同 `PaymentCallbackLogFlusher` 的做法，不是刷写时刻）。
 *
 * `session_id`/`route`/`content_ref` 均为前台自由传入的字符串，落库前
 * 已做长度截断（见 `StatPvFlusher`），不做进一步语义校验——`route`/
 * `content_ref` 是否对应真实存在的路由/内容，由前端自己保证，本表只负责
 * 如实记录。
 *
 * 保留期：`php think stat:prune`（本包新增），`ScheduleRegistry` 登记为
 * `stat_prune`（daily_at 05:30）。
 *
 * 索引：`session_id`（供按会话查询该会话的浏览路径）、`created_at`（供
 * `stat:prune` 按时间清理与 16B 聚合按时间窗扫描）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateStatPvTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_pv', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '埋点页面浏览明细（阶段16A，异步缓冲写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '明细行 ID'])
            ->addColumn('session_id', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '所属会话 session_id'])
            ->addColumn('route', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '前台自报路由标识，如 /vod/1'])
            ->addColumn('content_ref', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '内容标识，如 vod:1；无关联内容时留空'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '事件发生时间（编码进缓冲 member 的时刻，不是刷写时刻）'])
            ->addIndex(['session_id'], ['name' => 'idx_session_id'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
