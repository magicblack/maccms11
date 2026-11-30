<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 影片自动审核规则命中记录（阶段 17「监控与安全」计划任务包 17F「审核规则
 * 命中可观测性」，补足 `VodAuditRuleService`/`VodAuditService` 已交付的
 * 规则引擎，不重做匹配逻辑本身）。
 *
 * 为什么新建表而不是在 `vod_audit_rule` 上加一列计数：`GET
 * /admin/vod-audit-rules/:id/hits` 要求「命中次数 **与最近命中样本**」——
 * 样本是多条历史记录，天然无法压缩进配置表（`vod_audit_rule` 一条规则只有
 * 一行）里的一个标量列，必须是独立的、按行追加的表；「命中次数」由这张表
 * `COUNT(*)`/`WHERE rule_id=?` 现查即可，不再单独维护一份计数列——单一
 * 数据来源，避免像 17D 计划取舍所警惕的"两套计数对不上"。
 *
 * 与 `search_query_log`/`user_access_log`/`open_app_log` 同一模型：逐条
 * 追加的日志表，异步缓冲写入（`VodAuditRuleHitFlusher`，member 编码全部
 * 维度，field 固定 `count`，见该类文档）。`rule_name`/`vod_name` 都是命中
 * 当时的快照——规则或影片之后被改名/删除，历史命中记录仍可读。
 *
 * 不加外键（与全仓库既有风格一致）。索引 `idx_rule_id_created_at` 供
 * 「命中次数与最近命中样本」按规则查询，`idx_created_at` 供跨规则列表
 * `GET /admin/audit-hits` 按时间排序。
 */
final class CreateVodAuditRuleHitTable extends Migrator
{
    public function change(): void
    {
        $this->table('vod_audit_rule_hit', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '影片自动审核规则命中记录（异步缓冲写入）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '命中记录 ID'])
            ->addColumn('rule_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '冗余 vod_audit_rule.id，不加外键'])
            ->addColumn('rule_name', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '命中当时的规则名称快照'])
            ->addColumn('action', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '命中当时规则配置的 action：0待审 1通过 2驳回'])
            ->addColumn('vod_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '冗余 vod.id，不加外键'])
            ->addColumn('vod_name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '命中当时的影片名称快照'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '命中后写入影片的最终审核备注'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '落库刷写时刻的近似值（CounterBuffer 计数模型的已知偏差，同 user_access_log/search_query_log），不是真实命中发生的时刻'])
            ->addIndex(['rule_id', 'created_at'], ['name' => 'idx_rule_id_created_at'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
