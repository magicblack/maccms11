<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 抽样后的访问日志（阶段 17「监控与安全」计划任务包 17E，取舍 7）。
 *
 * 与 `open_app_log`/`payment_callback_log`/`search_query_log`/
 * `user_access_log` 同一模型：逐条追加的日志表，异步缓冲写入
 * （`AccessLogFlusher`，见该类 PHPDoc），不是累加计数。
 *
 * **只做抽样后的 PV 级访问记录，不是 `user_access_log`（登录/注册风控
 * 日志，阶段 7B 既有表）也不是 `user_record`（用户内容行为：收藏/播放/
 * 顶踩/评分，阶段 6/9 既有表）**——三者是完全不同的三张表，互不替代。
 * 用户行为日志按计划原文复用既有 `user_record`，不新建表；`mid` 取值
 * 空间占用穷举（1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga
 * 13=comment 顶踩去重占位）见交付报告，本包未新增取值。
 *
 * **取舍 7**：默认按比例抽样（`config.access_log.sample_rate`，百分比
 * 整数 0-100），但错误响应（5xx）与管理后台请求（路径以 `admin/` 开头）
 * 一律全量记录，写入路径见 `app\common\middleware\AccessLogSampler`。
 *
 * `ip` 落库前按 `app\common\util\IpTruncator::truncate()` 截断
 * （IPv4 掩末段/IPv6 掩后 80 位），与阶段 16A 埋点入库口径一致——
 * `UserAccessLogFlusher` 类文档明确把"是否脱敏、脱敏到什么粒度"这个
 * 决策留给了阶段 17，本表是这个决策的落点。
 *
 * `is_admin`：请求路径是否命中 `/admin/` 前缀的快照，供
 * `GET /admin/access-logs` 按维度筛选，也供验收标准 10"管理后台请求
 * 一律全量记录"的可查询证据，不需要每次都用 `path LIKE 'admin/%'`
 * 扫描。
 *
 * `created_at` 写的是刷写发生的时刻，不是真实请求发生的时刻——与
 * `open_app_log` 等既有日志型缓冲同一已知偏差（`CounterBuffer` 的
 * hIncrBy 计数模型丢失了"哪一次 incr 具体发生在什么时候"这个信息），
 * 最大偏差约等于 `config.buffer.interval`（默认 60 秒）加队列排队延迟。
 *
 * 保留期清理见 `php think access-log:prune`（取舍 8：保留期下限不可为
 * 0，且显著低于审计日志的保留期下限——访问日志是抽样后的 PV 级数据，
 * 事后追责价值远低于审计日志，见该命令类文档）。
 *
 * 新建表，`change()` 天然可逆，不需要 `hasTable()` 判断（同批既有先例
 * `CreateStatSessionTable` 等）。
 */
final class CreateAccessLogTable extends Migrator
{
    public function change(): void
    {
        $this->table('access_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '抽样后的访问日志（异步缓冲写入，定期归档）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '流水 ID'])
            ->addColumn('method', 'string', ['limit' => 10, 'null' => false, 'comment' => 'HTTP 方法'])
            ->addColumn('path', 'string', ['limit' => 255, 'null' => false, 'comment' => '请求路径（不含查询串）'])
            ->addColumn('status_code', 'smallinteger', ['signed' => false, 'null' => false, 'comment' => '响应 HTTP 状态码'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'comment' => '客户端来源 IP，落库前已按 IpTruncator 截断'])
            ->addColumn('is_admin', 'boolean', ['null' => false, 'default' => false, 'comment' => '请求路径是否命中 admin/ 前缀（取舍 7：管理后台请求一律全量记录）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '落库刷写时刻的近似值（CounterBuffer 计数模型的已知偏差），不是真实请求发生的时刻'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['is_admin', 'created_at'], ['name' => 'idx_is_admin_created_at'])
            ->addIndex(['status_code', 'created_at'], ['name' => 'idx_status_code_created_at'])
            ->create();
    }
}
