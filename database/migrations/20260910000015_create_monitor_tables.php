<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 由 schema 快照生成（分区 14），等价性由 schema diff 验收。
 * 以后调整结构请新增 migration，不要改本文件。
 */
final class CreateMonitorTables extends Migrator
{
    public function up(): void
    {
        $this->table('monitor_metric_min', ['id' => false, 'primary_key' => ['metric_key', 'stat_min'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-分钟级时序指标'])
            ->addColumn('metric_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标键，含维度，如 sys.cpu.pct'])
            ->addColumn('stat_min', 'datetime', ['null' => false, 'comment' => '分钟起点'])
            ->addColumn('metric_type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1=gauge 2=counter'])
            ->addColumn('metric_value', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该分钟的指标值'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['stat_min'], ['name' => 'idx_min'])
            ->create();

        $this->table('monitor_metric_hour', ['id' => false, 'primary_key' => ['metric_key', 'stat_hour'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-小时级时序指标'])
            ->addColumn('metric_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标键，含维度，如 sys.cpu.pct'])
            ->addColumn('stat_hour', 'datetime', ['null' => false, 'comment' => '整点起点'])
            ->addColumn('metric_type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '指标类型 1=gauge 2=counter'])
            ->addColumn('val_avg', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该小时均值'])
            ->addColumn('val_max', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该小时峰值'])
            ->addColumn('val_min', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该小时谷值'])
            ->addColumn('val_sum', 'decimal', ['precision' => 20, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该小时总和（counter 用）'])
            ->addColumn('sample_cnt', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该小时实际落库分钟数，<60 说明 cron 有漏跑'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['stat_hour'], ['name' => 'idx_hour'])
            ->create();

        $this->table('monitor_alert_rule', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-告警规则'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '规则 ID'])
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '规则名称'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '状态 0=停用 1=启用'])
            ->addColumn('source', 'string', ['limit' => 16, 'null' => false, 'default' => 'metric', 'comment' => 'metric|analytics'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '指标键'])
            ->addColumn('agg', 'string', ['limit' => 8, 'null' => false, 'default' => 'avg', 'comment' => '聚合方式 avg|max|min|sum|last|p95'])
            ->addColumn('window_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 5, 'comment' => '评估窗口（分钟）'])
            ->addColumn('op', 'string', ['limit' => 4, 'null' => false, 'default' => 'gt', 'comment' => '比较符 gt|gte|lt|lte'])
            ->addColumn('threshold', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '阈值'])
            ->addColumn('for_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 3, 'comment' => '持续 N 分钟才触发'])
            ->addColumn('severity', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 2, 'comment' => '级别 1=提示 2=警告 3=严重'])
            ->addColumn('silence_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 30, 'comment' => '同一事件重复通知的最小间隔（分钟）'])
            ->addColumn('recover_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 3, 'comment' => '连续 N 分钟不满足才判恢复'])
            ->addColumn('channels', 'json', ['null' => true, 'default' => null, 'comment' => '通道数组（v10 逗号串）'])
            ->addColumn('detect_mode', 'string', ['limit' => 16, 'null' => false, 'default' => 'threshold', 'comment' => '检测模式 threshold|yoy|mom|zscore|zerodrop'])
            ->addColumn('detect_param', 'json', ['null' => true, 'default' => null, 'comment' => '检测参数'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
            ->addIndex(['status', 'source'], ['name' => 'idx_status_source'])
            ->create();

        $this->table('monitor_alert_event', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-告警事件'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '事件 ID'])
            ->addColumn('rule_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '规则 ID -> monitor_alert_rule.id'])
            ->addColumn('rule_name', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '规则名快照'])
            ->addColumn('metric', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '指标键快照'])
            ->addColumn('severity', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 2, 'comment' => '级别 1=提示 2=警告 3=严重'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1触发中 2已恢复 3已确认'])
            ->addColumn('value', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '触发时的实际值'])
            ->addColumn('baseline', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '基线值（数据异常检测用）'])
            ->addColumn('threshold', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '触发时的阈值快照'])
            ->addColumn('summary', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '事件摘要'])
            ->addColumn('fingerprint', 'char', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '事件指纹 md5(rule_id|metric|dim)'])
            ->addColumn('start_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次触发时间'])
            ->addColumn('last_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次仍满足条件的时间'])
            ->addColumn('end_at', 'datetime', ['null' => true, 'default' => null, 'comment' => 'NULL=活跃中'])
            ->addColumn('notify_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '上次外发通知时间'])
            ->addColumn('notify_cnt', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '累计通知次数'])
            ->addColumn('notify_result', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '最近一次通知结果'])
            ->addIndex(['rule_id', 'start_at'], ['name' => 'idx_rule_start'])
            ->addIndex(['status', 'start_at'], ['name' => 'idx_status_start'])
            ->create();

        $this->table('monitor_state', ['id' => false, 'primary_key' => 'state_key', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-运行期状态（cron 心跳/基准/pending）'])
            ->addColumn('state_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '状态键'])
            ->addColumn('state_num', 'biginteger', ['null' => false, 'default' => 0, 'comment' => '数值槽，用于原子 CAS'])
            ->addColumn('state_val', 'json', ['null' => true, 'default' => null, 'comment' => '文本槽'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->create();

        $this->table('monitor_abnormal_access', ['id' => false, 'primary_key' => ['ip', 'stat_min'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-异常访问（IP×分钟聚合，v10 代理键去掉）'])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'comment' => '__overflow 表示超出追踪基数的聚合项'])
            ->addColumn('stat_min', 'datetime', ['null' => false, 'comment' => '分钟起点'])
            ->addColumn('hit_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该分钟该 IP 总请求数'])
            ->addColumn('err4_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '4xx 次数'])
            ->addColumn('err5_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '5xx 次数'])
            ->addColumn('scan_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '命中扫描路径特征次数'])
            ->addColumn('bad_ua_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'UA 为空或命中扫描器特征次数'])
            ->addColumn('blocked_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被限流拦截（429）次数'])
            ->addColumn('risk_score', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '风险分 0-100'])
            ->addColumn('level', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0低 1中 2高'])
            ->addColumn('last_ua', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '最近一次 User-Agent'])
            ->addColumn('last_path', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '最近一次请求路径'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['stat_min', 'level'], ['name' => 'idx_min_level'])
            ->addIndex(['risk_score'], ['name' => 'idx_score'])
            ->create();

        $this->table('malicious_domain', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '恶意域名黑名单'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('domain', 'string', ['limit' => 190, 'null' => false, 'default' => '', 'comment' => '恶意域名或特征串'])
            ->addColumn('type', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '1域名 2IP 3JS特征'])
            ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '备注'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '加入时间'])
            ->addIndex(['domain'], ['name' => 'uk_domain', 'unique' => true])
            ->create();

        // Phinx 0.13 不支持生成列，只能用原生 DDL 补上
        $this->execute('ALTER TABLE `monitor_alert_event` ADD COLUMN `end_key`         datetime     GENERATED ALWAYS AS (IFNULL(`end_at`,\'1970-01-01 00:00:00\')) STORED COMMENT \'把 NULL 折成哨兵值，使「同指纹只允许一个活跃事件」可由唯一键强制\' AFTER `end_at`, ADD UNIQUE KEY `uk_active` (`fingerprint`,`end_key`)');
    }

    public function down(): void
    {
        $this->table('malicious_domain')->drop()->save();
        $this->table('monitor_abnormal_access')->drop()->save();
        $this->table('monitor_state')->drop()->save();
        $this->table('monitor_alert_event')->drop()->save();
        $this->table('monitor_alert_rule')->drop()->save();
        $this->table('monitor_metric_hour')->drop()->save();
        $this->table('monitor_metric_min')->drop()->save();
    }
}
