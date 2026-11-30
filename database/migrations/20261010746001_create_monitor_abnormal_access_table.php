<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 异常访问 IP×分钟聚合：只落库达到可疑门槛的 IP，
 * 由 `AbnormalAccessDetector` 每分钟从 Valkey 取出已结束分钟的计数写入。列名、列宽、索引照 v10。
 *
 * 可逆、幂等：up 先判表是否存在，down 判存在再删。
 */
final class CreateMonitorAbnormalAccessTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('monitor_abnormal_access')) {
            return;
        }

        $this->table('monitor_abnormal_access', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-异常访问(IP×分钟聚合，，v10 mac_monitor_abnormal_access)'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '行 ID（v10 access_id）'])
            ->addColumn('access_ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '来源IP，__overflow 表示超出追踪基数的聚合项'])
            ->addColumn('stat_min', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '分钟起点 UNIX'])
            ->addColumn('hit_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该分钟该IP总请求数'])
            ->addColumn('err4_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '4xx 次数'])
            ->addColumn('err5_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '5xx 次数'])
            ->addColumn('scan_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '命中扫描路径特征次数'])
            ->addColumn('bad_ua_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'UA为空或命中扫描器特征次数'])
            ->addColumn('blocked_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '被防爬虫限流拦截(429)次数'])
            ->addColumn('risk_score', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '风险分 0-100'])
            ->addColumn('access_level', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0低 1中 2高'])
            ->addColumn('last_ua', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该分钟最后一次请求的 UA'])
            ->addColumn('last_path', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '该分钟最后一次请求的路径（小写）'])
            ->addColumn('updated_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '写入时刻 UNIX'])
            ->addIndex(['access_ip', 'stat_min'], ['name' => 'uk_ip_min', 'unique' => true])
            ->addIndex(['stat_min', 'access_level'], ['name' => 'idx_min_level'])
            ->addIndex(['risk_score'], ['name' => 'idx_score'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('monitor_abnormal_access')) {
            $this->table('monitor_abnormal_access')->drop()->save();
        }
    }
}
