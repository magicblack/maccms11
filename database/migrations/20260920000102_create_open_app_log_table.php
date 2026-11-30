<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 第三方应用调用流水（阶段 15「API 平台」计划任务包 15A「应用凭据」）。
 * 15D 的对外端点编排会往这里写实际调用记录，本包只交付表结构、异步缓冲
 * 写入路径（`OpenAppLogFlusher`，与 `search_query_log`/`user_access_log`
 * 同一模型，见该类 PHPDoc）与保留期清理命令，不实现真正的鉴权/编排逻辑。
 *
 * **分区 vs 定期归档**：全仓核实（`grep -rn 'PARTITION BY' database/
 * migrations app`）没有任何既有表使用 MySQL 原生分区，`buffer_flush_log`/
 * `notify`/`annex` 等同类"逐条追加的日志/流水表"全部走"保留天数 +
 * 定时清理命令"的既定范式（见 `NotifyPrune`/`AnnexPrune`）。原生分区需要
 * 额外的运维流程（按月/按天预建分区、DROP PARTITION 而不是 DELETE 才能
 * 拿到分区裁剪带来的收益），当前规模（第三方应用凭据是站长自己配置的，
 * 数量级是十到百，不是海量并发调用方）与仓库既有运维能力都撑不起这套
 * 流程，选择与既有范式一致的"定期归档"：`open_app.log_retain_days`
 * （config scope `open_app`，默认 90 天，同 `notify.retain_days` 量级）+
 * `php think open-app-log:prune` + `ScheduleRegistry` 的
 * `open_app_log_prune` 项（每天 04:40，见该文件），超过保留期的行直接
 * `DELETE`。索引 `idx_app_id_created_at` 供 15C 的 `usage` 端点按应用 +
 * 时间窗聚合，`idx_created_at` 供本表自身的清理命令定位过期行。
 *
 * 不加外键（与全仓库既有风格一致，`app_id` 冗余落 `app_key`——应用被删除
 * 后历史调用记录仍可追溯是哪个 app_key 发起的）。
 */
final class CreateOpenAppLogTable extends Migrator
{
    public function change(): void
    {
        $this->table('open_app_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '第三方应用调用流水（异步缓冲写入，定期归档）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '流水 ID'])
            ->addColumn('app_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '冗余 open_app.id，不加外键'])
            ->addColumn('app_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '冗余调用发生时的 app_key，应用被删除后仍可追溯'])
            ->addColumn('method', 'string', ['limit' => 10, 'null' => false, 'comment' => 'HTTP 方法'])
            ->addColumn('path', 'string', ['limit' => 255, 'null' => false, 'comment' => '请求路径（不含查询串）'])
            ->addColumn('status_code', 'smallinteger', ['signed' => false, 'null' => false, 'comment' => '响应 HTTP 状态码'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'comment' => '客户端来源 IP'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '落库刷写时刻的近似值（CounterBuffer 计数模型的已知偏差，同 user_access_log/search_query_log），不是真实调用发生的时刻'])
            ->addIndex(['app_id', 'created_at'], ['name' => 'idx_app_id_created_at'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
