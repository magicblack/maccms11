<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 埋点会话台账（阶段 16「AI 与数据分析」计划任务包 16A「埋点收集与明细
 * 存储」，取舍 5/8）。会话由 `POST /api/pv`/`POST /api/events` 首次触达时
 * 服务端生成（`app\common\service\analytics\SessionIdGenerator`，32 位
 * 十六进制随机串，**不由 uid 派生**——本表不落任何用户标识列，见任务包
 * 交付报告「取舍 8 落地」），后续同一 session 的触达只延长 `ended_at`。
 *
 * **写入走异步缓冲，不在请求内 `INSERT`**（取舍 5）：`config/buffer.php`
 * 的 `stat_session` 缓冲名，`app\common\buffer\flusher\StatSessionFlusher`
 * 用 `INSERT ... ON DUPLICATE KEY UPDATE` 按 `session_id` 幂等合并——首次
 * 落库写入 `first_source`/`device_category`/`ip_truncated`/`started_at`，
 * 之后同一 session 的重复触达只把 `ended_at` 前移到更晚（`GREATEST`），不
 * 覆盖首次值，见该类文档「近似语义」。
 *
 * **`ip_truncated`**：入库前已按取舍 8 截断（默认 IPv4 掩末段、IPv6 掩后
 * 80 位，见 `app\common\util\IpTruncator`），本表从不存储未截断的原始 IP。
 * **`device_category`**：`app\common\util\DeviceCategoryClassifier` 从
 * User-Agent 归一化出的类别（`desktop`/`mobile`/`tablet`/`bot`/
 * `unknown`），本表不存储原始 User-Agent 字符串。
 *
 * 保留期：`php think stat:prune`（本包新增，见该命令类文档），
 * `ScheduleRegistry` 登记为 `stat_prune`（daily_at 05:30）。
 *
 * 索引：`session_id` 唯一（供 `INSERT ... ON DUPLICATE KEY UPDATE` 命中）、
 * `started_at`/`ended_at` 各一个（供 `stat:prune` 按时间清理与将来 16B 聚合
 * 按时间窗扫描）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表），新建表不需要
 * 额外的内容比对保护（同 `20260920000201_create_payment_callback_log_table.php`
 * 的既定写法）。
 */
final class CreateStatSessionTable extends Migrator
{
    public function change(): void
    {
        $this->table('stat_session', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '埋点会话（阶段16A，异步缓冲写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '会话行 ID'])
            ->addColumn('session_id', 'string', ['limit' => 32, 'null' => false, 'comment' => '32 位十六进制随机串，服务端生成，不由 uid 派生'])
            ->addColumn('first_source', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '首次触达时的来源/渠道标识（前台自由传入，仅首次落库生效）'])
            ->addColumn('device_category', 'string', ['limit' => 20, 'null' => false, 'default' => 'unknown', 'comment' => '归一化设备类别：desktop/mobile/tablet/bot/unknown，不存原始 User-Agent'])
            ->addColumn('ip_truncated', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '按取舍 8 截断后的来源 IP，不是原始 IP'])
            ->addColumn('started_at', 'datetime', ['null' => false, 'comment' => '会话首次触达时间'])
            ->addColumn('ended_at', 'datetime', ['null' => false, 'comment' => '会话最近一次触达时间'])
            ->addIndex(['session_id'], ['name' => 'uk_session_id', 'unique' => true])
            ->addIndex(['started_at'], ['name' => 'idx_started_at'])
            ->addIndex(['ended_at'], ['name' => 'idx_ended_at'])
            ->create();
    }
}
