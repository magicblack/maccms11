<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 异常访问检测事件（阶段 17「监控与安全」计划任务包 17D，取舍 5/6）。
 *
 * `AnomalyDetector`（`php think anomaly:detect`，周期性执行）每次判定
 * 命中阈值时 upsert 一行：同一 `type`+`ip_or_segment` 在窗口内重复命中
 * 只累加 `hit_count`/推进 `last_seen_at`，不重复插入新行（否则高频攻击
 * 场景下本表会比被检测的流量增长得更快）。见 `uk_type_ip` 唯一键与
 * `AnomalyDetector::recordHit()` 类文档。
 *
 * 四种 `type`（计划原文）：
 * - `high_frequency`：短窗口内来自同一 IP 段的请求量超阈值
 *   （数据源：`access_log`，阶段 17E，按 `ip` 分组计数）。
 * - `sensitive_path`：命中敏感路径特征串的请求超阈值（数据源同上，
 *   按 `path` 匹配 `config.security.sensitive_path_patterns`）。
 * - `login_bruteforce`：后台登录失败超阈值（数据源：
 *   `app\common\service\AdminAuthService` 既有登录限流器按 IP 维度的
 *   Valkey 计数器，只读不新增计数链路）。
 * - `ua_anomaly`：管理后台写入类请求中出现异常 UA 类别超阈值（数据源：
 *   `admin_audit`，阶段 17A，按 `ip_truncated`+`ua_category` 分组）。
 *
 * `disposition`：
 * - `block`：写入类请求触发，白名单外且自动封禁总开关打开时联动
 *   `ip_block`。
 * - `throttle`：读取类请求触发（取舍 5：「读取类端点在超阈值时只降速
 *   不封」），联动 Valkey 短期限速标记，不产生 `ip_block` 行。
 * - `ignore`：命中阈值但因白名单/自动封禁总开关关闭而不做任何联动
 *   动作，仍然记录事件供人工复核（取舍 5「必须有原因可供申诉与复核」
 *   的一部分——不动作也要留痕，否则站长无法知道白名单挡下了什么）。
 *
 * `ip_or_segment` 与 `ip_block.ip_or_cidr` 同一取值空间（`high_frequency`/
 * `sensitive_path` 来自 `access_log.ip`，已经是 `IpTruncator::truncate()`
 * 截断后的段地址；`login_bruteforce`/`ua_anomaly` 来自截断/聚合后的
 * IP，与各自数据源的截断口径一致），不落原始未截断 IP。
 *
 * 不加外键（同仓库既有日志表风格）。`uk_type_ip` 保证同一类型同一 IP
 * 段的“进行中窗口”只有一行，供 upsert；`idx_created_at`/`idx_last_seen_at`
 * 供列表按时间排序与保留期清理（`php think security:prune`）。
 */
final class CreateAccessAnomalyTable extends Migrator
{
    public function change(): void
    {
        $this->table('access_anomaly', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '异常访问检测事件（阶段17D）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '事件行 ID'])
            ->addColumn('type', 'string', ['limit' => 30, 'null' => false, 'comment' => 'high_frequency/sensitive_path/login_bruteforce/ua_anomaly'])
            ->addColumn('ip_or_segment', 'string', ['limit' => 64, 'null' => false, 'comment' => '截断/聚合后的来源 IP 或网段'])
            ->addColumn('matched_rule', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '命中的规则描述（阈值/窗口/模式），供人工复核可读'])
            ->addColumn('hit_count', 'integer', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '本窗口累计命中次数'])
            ->addColumn('disposition', 'string', ['limit' => 20, 'null' => false, 'comment' => 'block/throttle/ignore'])
            ->addColumn('reason', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '处置原因（可读文案，供申诉与复核）'])
            ->addColumn('first_seen_at', 'datetime', ['null' => false, 'comment' => '本窗口首次命中时间'])
            ->addColumn('last_seen_at', 'datetime', ['null' => false, 'comment' => '最近一次命中时间'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '事件行创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => false, 'comment' => '事件行最近更新时间'])
            ->addIndex(['type', 'ip_or_segment'], ['name' => 'uk_type_ip', 'unique' => true])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['last_seen_at'], ['name' => 'idx_last_seen_at'])
            ->create();
    }
}
