<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：运营报表行为块改读日预聚合，请求里不再扫 `stat_pv` / `stat_session`。
 *
 * `stat:rollup --granularity=day` 在写 `stat_day` 的同一事务里覆盖当日：
 * - `stat_path_day`：每个 route 的 PV 与 `stay_ms` 合计（报表用合计 / 次数还原 AVG）；
 * - `stat_flow_day`：`prev_path <> ''` 的每个 (上一页, 本页) 次数；
 * - `stat_day.session_duration_sec_sum` / `session_is_bounce_count`：当日开始会话的
 *   `SUM(duration_sec)` 与 `SUM(is_bounce)`。`bounce_session_count` 是另一口径
 *   （整个 `stat_pv` 里该会话出现次数 ≤ 1），行为块不用它。
 *
 * 可逆、幂等：表和列都先判断再动。重复 up/down 不报错。
 * 不在本迁移里回补历史：线上 `stat_pv` 数千万行，回补留给发布后的 `stat:rollup --at=`。
 */
final class AddStatBehaviorDayTables extends Migrator
{
    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    private static function dayColumns(): array
    {
        return [
            'session_duration_sec_sum' => ['biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日开始会话的 duration_sec 合计（行为块平均停留的分子）']],
            'session_is_bounce_count'  => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日开始会话里 is_bounce=1 的个数（行为块跳出率的分子，不同于 bounce_session_count）']],
        ];
    }

    public function up(): void
    {
        if ($this->hasTable('stat_day')) {
            $table   = $this->table('stat_day');
            $changed = false;
            foreach (self::dayColumns() as $column => [$type, $options]) {
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, $type, $options);
                    $changed = true;
                }
            }
            if ($changed) {
                $table->update();
            }
        }

        if (!$this->hasTable('stat_path_day')) {
            $this->table('stat_path_day', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '路径按日聚合'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
                ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '日期'])
                ->addColumn('route', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '页面路径，同 stat_pv.route'])
                ->addColumn('pv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日该路径 PV'])
                ->addColumn('stay_ms_sum', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日该路径 stay_ms 合计，平均停留 = 此列 / pv_count'])
                ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '最近一次计算时间'])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('updated_at', 'datetime', ['null' => false])
                ->addIndex(['bucket_date', 'route'], ['name' => 'uk_bucket_route', 'unique' => true])
                ->create();
        }

        if (!$this->hasTable('stat_flow_day')) {
            $this->table('stat_flow_day', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '路径流转按日聚合'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
                ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '日期'])
                ->addColumn('prev_path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '上一页路径，同 stat_pv.prev_path；空串不入库'])
                ->addColumn('route', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '本页路径，同 stat_pv.route'])
                ->addColumn('flow_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日该流转次数'])
                ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '最近一次计算时间'])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('updated_at', 'datetime', ['null' => false])
                ->addIndex(['bucket_date'], ['name' => 'idx_bucket_date'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('stat_flow_day')) {
            $this->table('stat_flow_day')->drop()->save();
        }
        if ($this->hasTable('stat_path_day')) {
            $this->table('stat_path_day')->drop()->save();
        }

        if ($this->hasTable('stat_day')) {
            $table   = $this->table('stat_day');
            $changed = false;
            foreach (array_keys(self::dayColumns()) as $column) {
                if ($table->hasColumn($column)) {
                    $table->removeColumn($column);
                    $changed = true;
                }
            }
            if ($changed) {
                $table->update();
            }
        }
    }
}
