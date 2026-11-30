<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\Step;
use think\facade\Db;

/**
 * 不迁移的 v10 表逐表报残留行数。只读，不写目标库。
 * 让站长在迁移报告里看到哪些数据留在了 v10，以及为什么不迁。源库里不存在的表跳过（旧版本 v10 可能没有这些表）。
 */
final class LegacyTablesStep implements Step
{
    /** @var array<string, string> 表名（不含前缀） => 不迁原因 */
    private const TABLES = [
        'user_profile'     => '派生画像，v11 每日 user:profile-calc 重算',
        'ext_provider'     => '联合搜索快照，v11 首次同步重建',
        'ext_source_item'  => '外部条目缓存，v11 首次同步重建',
        'ext_source_map'   => '外部条目映射，v11 首次同步重建',
        'ext_search_cache' => '带过期时间的搜索缓存',
        'ext_sync_job'     => '自动生成的同步任务，v11 首次同步重建',
        'ext_sync_log'     => '同步运行日志',
        'content_quality'  => '质量分算法不同，迁移后运行 php think quality:rebuild',
        'monitor_state'    => '监控运行期状态',
    ];

    public function name(): string
    {
        return 'legacy_tables';
    }

    public function precheck(Report $report): void
    {
        $this->report($report);
    }

    public function run(Report $report): void
    {
        $this->report($report);
    }

    private function report(Report $report): void
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        foreach (self::TABLES as $table => $reason) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            try {
                $count = (int) $query->name($table)->count();
            } catch (\Throwable) {
                continue;
            }
            $report->info($this->name(), ReportCode::TABLE_NOT_MIGRATED, 'mac_' . $table, 0, "mac_{$table} 不迁移（{$reason}），残留 {$count} 行");
        }
    }
}
