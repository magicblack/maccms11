<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 运营统计聚合补齐 v10 报表所需的存储（，v10 `install/sql/install.sql` 的 `mac_analytics_day_overview`/
 * `mac_analytics_hour_dim`/`mac_analytics_content_day`/`mac_analytics_retention_cohort`，写入方
 * `application/common/util/AnalyticsAggregator.php`）。指标口径见 。
 *
 * - `stat_day` 补 v10 日汇总的指标列（全部 NOT NULL 带默认值，既有行读到 0）；
 * - `stat_day_dim.dim_key` 放宽到 100（channel 取 `stat_session.first_source`，宽 100；os/browser 宽 32）；
 * - 新表 `stat_hour_dim`（小时维度，v10 只写 all 与 device）、`stat_content_day`（内容按日效果）；
 * - `stat_retention` 加 `cohort_type`（`visitor` = 既有首访访客留存，`register` = v10 注册会员留存），
 *   唯一键改为 `(cohort_date, cohort_type, interval_days)`。
 *
 * 可逆、幂等：逐列、逐表、逐索引先判断。down 先删 `cohort_type<>'visitor'` 的留存行，否则恢复旧唯一键会撞键。
 */
final class AddV10ReportToStatTables extends Migrator
{
    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    private static function dayColumns(): array
    {
        $int   = static fn (string $comment): array => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => $comment]];
        $money = static fn (string $comment): array => ['decimal', ['precision' => 12, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => $comment]];
        $rate  = static fn (string $comment): array => ['decimal', ['precision' => 5, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => $comment]];

        return [
            'new_reg'                  => $int('当日注册会员数'),
            'user_login_dau'           => $int('当日登录会员数（user.login_at 在当日）'),
            'user_active_mau'          => $int('近 30 天登录会员数（含当日）'),
            'order_paid_cnt'           => $int('当日已支付订单数（payment_order status=1，按 paid_at）'),
            'order_paid_amount'        => $money('当日已支付订单金额'),
            'recharge_amount'          => $money('当日已支付储值订单金额（不含会员升级订单）'),
            'ad_impression'            => $int('当日广告曝光事件数'),
            'ad_click'                 => $int('当日广告点击事件数'),
            'avg_session_duration_sec' => $int('当日开始会话的平均时长（秒）'),
            'retention_d1'             => $rate('注册会员次日留存（%）：前 1 天注册者当日有会话的比例'),
            'retention_d7'             => $rate('注册会员 7 日留存（%）'),
            'retention_d30'            => $rate('注册会员 30 日留存（%）'),
            'pv_web'                   => $int('当日 PV（设备 web）'),
            'pv_h5'                    => $int('当日 PV（设备 h5）'),
            'pv_android'               => $int('当日 PV（设备 android）'),
            'pv_ios'                   => $int('当日 PV（设备 ios）'),
            'pv_other'                 => $int('当日 PV（其它设备）'),
        ];
    }

    public function up(): void
    {
        if ($this->hasTable('stat_day')) {
            $table = $this->table('stat_day');
            foreach (self::dayColumns() as $column => [$type, $options]) {
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, $type, $options);
                }
            }
            $table->update();
        }

        if ($this->hasTable('stat_day_dim')) {
            $this->table('stat_day_dim')
                ->changeColumn('dim_type', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度类型 device/os/browser/channel/region/category'])
                ->changeColumn('dim_key', 'string', ['limit' => 100, 'null' => false, 'comment' => '维度取值；region 为省份简码，category 为 type_<分类 id>，取不到为 other'])
                ->update();
        }

        if (!$this->hasTable('stat_hour_dim')) {
            $this->table('stat_hour_dim', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '小时粒度维度聚合'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '聚合行 ID'])
                ->addColumn('bucket_start', 'datetime', ['null' => false, 'comment' => '小时起点'])
                ->addColumn('dim_type', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度类型：all（dim_key 为空串）/device'])
                ->addColumn('dim_key', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '维度取值'])
                ->addColumn('pv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该小时 PV 数'])
                ->addColumn('uv_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该小时 PV 的去重访客数'])
                ->addColumn('session_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该小时 PV 的去重会话数'])
                ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '最近一次计算时间'])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('updated_at', 'datetime', ['null' => false])
                ->addIndex(['bucket_start', 'dim_type', 'dim_key'], ['name' => 'uk_bucket_dim', 'unique' => true])
                ->create();
        }

        if (!$this->hasTable('stat_content_day')) {
            $this->table('stat_content_day', ['id' => false, 'primary_key' => ['bucket_date', 'mid', 'content_id'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容按日效果'])
                ->addColumn('bucket_date', 'date', ['null' => false, 'comment' => '日期'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '模块 1=vod 2=art 12=manga'])
                ->addColumn('content_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID'])
                ->addColumn('type_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '分类 ID'])
                ->addColumn('view_pv', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '浏览 PV'])
                ->addColumn('view_uv', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '浏览去重访客'])
                ->addColumn('play_or_read_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '播放/阅读次数（v10 同 view_pv）'])
                ->addColumn('avg_stay_ms', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '平均停留毫秒'])
                ->addColumn('bounce_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '所属会话为跳出会话的浏览数'])
                ->addColumn('collect_add', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日新增收藏'])
                ->addColumn('want_add', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日新增想看'])
                ->addColumn('order_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日积分解锁/购买次数（user_record type=1）'])
                ->addColumn('order_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '当日积分解锁/购买积分合计'])
                ->addColumn('computed_at', 'datetime', ['null' => false, 'comment' => '最近一次计算时间'])
                ->addIndex(['bucket_date', 'view_pv'], ['name' => 'idx_date_pv'])
                ->create();
        }

        if ($this->hasTable('stat_retention')) {
            $table = $this->table('stat_retention');
            if (!$table->hasColumn('cohort_type')) {
                $table->addColumn('cohort_type', 'string', ['limit' => 16, 'null' => false, 'default' => 'visitor', 'after' => 'cohort_date', 'comment' => 'visitor=首访访客留存（stat:retention） register=注册会员留存（v10，stat:rollup 日汇总）'])->update();
            }
            $table = $this->table('stat_retention');
            if (!$table->hasIndexByName('uk_cohort_type_interval')) {
                $table->addIndex(['cohort_date', 'cohort_type', 'interval_days'], ['name' => 'uk_cohort_type_interval', 'unique' => true])->update();
            }
            $table = $this->table('stat_retention');
            if ($table->hasIndexByName('uk_cohort_interval')) {
                $table->removeIndexByName('uk_cohort_interval')->update();
            }
        }
    }

    public function down(): void
    {
        if ($this->hasTable('stat_retention')) {
            $table = $this->table('stat_retention');
            if ($table->hasColumn('cohort_type')) {
                $this->execute("DELETE FROM `{$table->getName()}` WHERE cohort_type <> 'visitor'");
            }
            if (!$table->hasIndexByName('uk_cohort_interval')) {
                $table->addIndex(['cohort_date', 'interval_days'], ['name' => 'uk_cohort_interval', 'unique' => true])->update();
            }
            $table = $this->table('stat_retention');
            if ($table->hasIndexByName('uk_cohort_type_interval')) {
                $table->removeIndexByName('uk_cohort_type_interval')->update();
            }
            $table = $this->table('stat_retention');
            if ($table->hasColumn('cohort_type')) {
                $table->removeColumn('cohort_type')->update();
            }
        }

        if ($this->hasTable('stat_content_day')) {
            $this->table('stat_content_day')->drop()->save();
        }
        if ($this->hasTable('stat_hour_dim')) {
            $this->table('stat_hour_dim')->drop()->save();
        }

        if ($this->hasTable('stat_day_dim')) {
            // 收窄前删掉超长取值的行（只可能是本迁移之后新增维度写入的），否则 changeColumn 在严格模式下报 Data too long
            $name = $this->table('stat_day_dim')->getName();
            $this->execute("DELETE FROM `{$name}` WHERE CHAR_LENGTH(dim_key) > 16");
            $this->table('stat_day_dim')
                ->changeColumn('dim_key', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度取值：region 为省份简码，无法解析为 other'])
                ->changeColumn('dim_type', 'string', ['limit' => 16, 'null' => false, 'comment' => '维度类型，当前只有 region'])
                ->update();
        }

        if ($this->hasTable('stat_day')) {
            $table = $this->table('stat_day');
            foreach (array_keys(self::dayColumns()) as $column) {
                if ($table->hasColumn($column)) {
                    $table->removeColumn($column);
                }
            }
            $table->update();
        }
    }
}
