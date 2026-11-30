<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 日粒度维度聚合表。由 `stat:rollup --granularity=day` 在写 `stat_day`
 * 的同一事务里一并写入，一行 = 某日某维度的某个取值。当前只有 `dim_type='region'`（`dim_key` 为省份简码，
 * 无法解析的并入 `other`）；其余维度（设备/渠道等）不在本 issue 范围，以后在同一张表上加 `dim_type` 即可。
 *
 * 字段口径与 `stat_day` 一致（见 `docs/contracts/admin-analytics.md`）：
 * - `pv_count`：当日 `stat_pv` 行数，按该 PV 所属会话的维度取值归组（会话可以是前一天开始的）；
 * - `session_count`：`started_at` 落在当日的会话数；
 * - `uv_count`：上述会话按 `(ip_truncated, device_category)` 去重数（近似 UV，不是精确的人）。
 *
 * **幂等**：`StatRollupService::rollupDay()` 同一事务内先删该日该 `dim_type` 的全部行再插入；
 * 唯一键 `(bucket_date, dim_type, dim_key)` 是这个幂等设计的基础。
 *
 * 可逆、幂等：up 先判表是否存在；down 的 `drop()` 对已不存在的表本身不报错（容器内实测，见
 * `tests/Feature/Migration/Stage334StatRegionMigrationTest.php`），所以不再叠一层判断。
 */
final class CreateStatDayDimTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('stat_day_dim')) {
            return;
        }

        $this->table('stat_day_dim', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '日粒度维度聚合'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
            ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '日期'])
            ->addColumn('dim_type', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度类型，当前只有 region'])
            ->addColumn('dim_key', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度取值：region 为省份简码，无法解析为 other'])
            ->addColumn('pv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日 PV 数（按 PV 所属会话的维度取值归组）'])
            ->addColumn('uv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日近似 UV 数（按 ip_truncated+device_category 去重）'])
            ->addColumn('session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日新起会话数'])
            ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '本行最近一次被 stat:rollup 计算/覆盖的时间'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['bucket_date', 'dim_type', 'dim_key'], ['name' => 'uk_bucket_dim', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('stat_day_dim')->drop()->save();
    }
}
