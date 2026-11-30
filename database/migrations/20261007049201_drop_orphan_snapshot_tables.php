<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：删除 19 张孤儿表——早期 schema 快照克隆出来、应用代码零引用的表（确认方法见 ）。
 *
 * v11 真正在用的对应表是 `admin_audit`、`stat_*`、`metric_*`/`alert_*`/`access_anomaly`、`content_quality_score`、`ai_suggestion`；
 * v10 同名表的数据由 v10:migrate迁进这些在用的表，不进克隆表。
 *
 * 不改原建表迁移（已部署的库按版本号顺序执行）。`down()` 把原建表迁移里的定义逐字搬回来（含 `monitor_alert_event` 建表后
 * 补的生成列 `end_key` 与唯一键 `uk_active`），回滚后结构与原来一致；
 * 两个方向都按表是否存在跳过，重复执行不出错。
 */
final class DropOrphanSnapshotTables extends Migrator
{
    private const TABLES = [
        'admin_audit_log',
        'seo_script',
        'content_ai_annotation',
        'content_quality',
        'analytics_session',
        'analytics_pageview',
        'analytics_event',
        'analytics_day_overview',
        'analytics_day_dim',
        'analytics_hour_dim',
        'analytics_content_day',
        'analytics_retention_cohort',
        'monitor_metric_min',
        'monitor_metric_hour',
        'monitor_alert_rule',
        'monitor_alert_event',
        'monitor_state',
        'monitor_abnormal_access',
        'malicious_domain',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('admin_audit_log')) {
            $this->table('admin_audit_log', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '后台操作审计日志'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '日志 ID'])
                ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '管理员 ID'])
                ->addColumn('admin_name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '快照，账号删除后仍可读'])
                ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => '', 'comment' => '操作来源 IP'])
                ->addColumn('method', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => 'HTTP 方法'])
                ->addColumn('route', 'string', ['limit' => 128, 'null' => false, 'default' => '', 'comment' => '路由标识'])
                ->addColumn('uri', 'string', ['limit' => 2048, 'null' => false, 'default' => '', 'comment' => '完整请求 URI'])
                ->addColumn('http_code', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '响应状态码'])
                ->addColumn('payload', 'json', ['null' => true, 'default' => null, 'comment' => '请求参数（已脱敏）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '操作时间'])
                ->addIndex(['admin_id', 'created_at'], ['name' => 'idx_admin_time'])
                ->addIndex(['created_at'], ['name' => 'idx_time'])
                ->addIndex(['route'], ['name' => 'idx_route', 'limit' => ['route' => 64]])
                ->create();
        }
        if (!$this->hasTable('seo_script')) {
            $this->table('seo_script', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '第三方统计脚本'])
                ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '脚本 ID'])
                ->addColumn('name', 'string', ['limit' => 50, 'null' => false, 'default' => '', 'comment' => '脚本名称（唯一）'])
                ->addColumn('content', 'text', ['null' => true, 'default' => null, 'comment' => '脚本内容，原样输出到页面'])
                ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=停用 1=启用'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '添加时间'])
                ->addIndex(['name'], ['name' => 'uk_name', 'unique' => true])
                ->create();
        }
        if (!$this->hasTable('content_ai_annotation')) {
            $this->table('content_ai_annotation', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容 AI 标注待采纳队列'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '标注 ID'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容模块'])
                ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID'])
                ->addColumn('tags', 'json', ['null' => true, 'default' => null, 'comment' => 'AI 建议标签数组（v10 逗号串）'])
                ->addColumn('summary', 'string', ['limit' => 1000, 'null' => false, 'default' => '', 'comment' => 'AI 建议摘要'])
                ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'AI 建议分类'])
                ->addColumn('confidence', 'decimal', ['precision' => 4, 'scale' => 3, 'signed' => false, 'null' => false, 'default' => '0.000', 'comment' => '模型自评置信度 0-1'])
                ->addColumn('source_hash', 'char', ['limit' => 40, 'null' => false, 'default' => '', 'comment' => '源文本 SHA1，用于变更检测'])
                ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0待采纳 1已采纳 2已拒绝 3生成失败'])
                ->addColumn('provider', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => 'AI 服务商标识'])
                ->addColumn('model', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => 'AI 模型名'])
                ->addColumn('error_msg', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '生成失败原因'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次生成时间'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '更新时间'])
                ->addIndex(['mid', 'rid'], ['name' => 'uk_obj', 'unique' => true])
                ->addIndex(['status'], ['name' => 'idx_status'])
                ->addIndex(['updated_at'], ['name' => 'idx_updated'])
                ->create();
        }
        if (!$this->hasTable('content_quality')) {
            $this->table('content_quality', ['id' => false, 'primary_key' => ['mid', 'rid'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容质量分（v10 代理键去掉）'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块'])
                ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID'])
                ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容分类 ID，冗余便于按类分析'])
                ->addColumn('score_total', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '综合质量分'])
                ->addColumn('score_behavior', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '行为分（播放/停留）'])
                ->addColumn('score_interact', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '互动分（评论/收藏/分享）'])
                ->addColumn('score_complete', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '完整度分（资料齐全度）'])
                ->addColumn('score_fresh', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '新鲜度分'])
                ->addColumn('is_cold_start', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '是否冷启动内容 0=否 1=是'])
                ->addColumn('calc_date', 'date', ['null' => true, 'default' => null, 'comment' => '计算日期'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次计算时间'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近重算时间'])
                ->addIndex(['mid', 'score_total'], ['name' => 'idx_score'])
                ->addIndex(['type_id'], ['name' => 'idx_type'])
                ->create();
        }
        if (!$this->hasTable('analytics_session')) {
            $this->table('analytics_session', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-会话'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '会话 ID'])
                ->addColumn('session_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '服务端生成或客户端上报的会话标识'])
                ->addColumn('visitor_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '匿名访客标识（cookie/device）'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=未登录'])
                ->addColumn('device_type', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '设备类型 web/h5/android/ios'])
                ->addColumn('os', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '操作系统'])
                ->addColumn('browser', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '浏览器'])
                ->addColumn('app_version', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => '客户端版本号'])
                ->addColumn('region_code', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '地区简码'])
                ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => '会话语言（URL 前缀）'])
                ->addColumn('channel', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '来源渠道 utm/应用市场等'])
                ->addColumn('entry_path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '落地路径'])
                ->addColumn('exit_path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '离开前最后路径'])
                ->addColumn('page_count', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话内页面浏览数'])
                ->addColumn('duration_sec', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话时长（秒）'])
                ->addColumn('is_bounce', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '是否跳出会话 0=否 1=是（仅 1 次浏览）'])
                ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '会话开始时间'])
                ->addColumn('ended_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '会话结束时间'])
                ->addIndex(['session_key'], ['name' => 'uk_session_key', 'unique' => true])
                ->addIndex(['started_at'], ['name' => 'idx_started'])
                ->addIndex(['user_id'], ['name' => 'idx_user'])
                ->addIndex(['visitor_id'], ['name' => 'idx_visitor'])
                ->addIndex(['device_type', 'started_at'], ['name' => 'idx_device_date'])
                ->create();
        }
        if (!$this->hasTable('analytics_pageview')) {
            $this->table('analytics_pageview', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-页面浏览明细'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '浏览 ID'])
                ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话 ID -> analytics_session.id'])
                ->addColumn('visitor_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '匿名访客标识（cookie/device）'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=未登录'])
                ->addColumn('path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '路径或路由'])
                ->addColumn('lang', 'string', ['limit' => 12, 'null' => false, 'default' => '', 'comment' => 'URL 语言前缀'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容模块，0=非内容页'])
                ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID，0=非内容页'])
                ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容分类 ID，便于按类聚合'])
                ->addColumn('stay_ms', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '停留毫秒（离开页或心跳上报）'])
                ->addColumn('prev_path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '上一页路径，用于路径漏斗'])
                ->addColumn('referer_host', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '来源域名'])
                ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '统计日（站点时区自然日）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '浏览时间'])
                ->addIndex(['session_id', 'created_at'], ['name' => 'idx_session_time'])
                ->addIndex(['stat_date'], ['name' => 'idx_stat_date'])
                ->addIndex(['mid', 'rid', 'created_at'], ['name' => 'idx_content'])
                ->addIndex(['type_id', 'created_at'], ['name' => 'idx_type_time'])
                ->create();
        }
        if (!$this->hasTable('analytics_event')) {
            $this->table('analytics_event', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-通用事件'])
                ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '事件 ID'])
                ->addColumn('code', 'string', ['limit' => 48, 'null' => false, 'comment' => '事件编码 ad_click / pay_intent / …'])
                ->addColumn('session_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话 ID -> analytics_session.id'])
                ->addColumn('visitor_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '匿名访客标识（cookie/device）'])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID，0=未登录'])
                ->addColumn('device_type', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '设备类型 web/h5/android/ios'])
                ->addColumn('region_code', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => '地区简码'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联内容模块，0=无'])
                ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联内容 ID，0=无'])
                ->addColumn('props', 'json', ['null' => true, 'default' => null, 'comment' => '事件扩展属性'])
                ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '统计日（站点时区自然日）'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '事件时间'])
                ->addIndex(['code', 'created_at'], ['name' => 'idx_event_time'])
                ->addIndex(['stat_date'], ['name' => 'idx_stat_date'])
                ->addIndex(['session_id'], ['name' => 'idx_session'])
                ->addIndex(['user_id', 'created_at'], ['name' => 'idx_user_time'])
                ->create();
        }
        if (!$this->hasTable('analytics_day_overview')) {
            $this->table('analytics_day_overview', ['id' => false, 'primary_key' => 'stat_date', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-全站按日汇总'])
                ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '统计日（站点时区自然日）'])
                ->addColumn('pv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '页面浏览量'])
                ->addColumn('uv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '独立访客数'])
                ->addColumn('session_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话数'])
                ->addColumn('new_reg', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '新注册用户数'])
                ->addColumn('user_login_dau', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '登录日活（当日有登录行为的用户数）'])
                ->addColumn('user_active_mau', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '月活（自然月内去重活跃）'])
                ->addColumn('order_paid_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已支付订单笔数'])
                ->addColumn('order_paid_amount', 'decimal', ['precision' => 14, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '已支付订单金额'])
                ->addColumn('recharge_amount', 'decimal', ['precision' => 14, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '充值类金额'])
                ->addColumn('ad_impression', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '广告曝光数'])
                ->addColumn('ad_click', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '广告点击数'])
                ->addColumn('avg_session_duration_sec', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '平均会话时长（秒）'])
                ->addColumn('bounce_rate', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '跳出率 0-100'])
                ->addColumn('retention_d1', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '次日留存率 0-100'])
                ->addColumn('retention_d7', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '7 日留存率 0-100'])
                ->addColumn('retention_d30', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => false, 'default' => '0.00', 'comment' => '30 日留存率 0-100'])
                ->addColumn('pv_web', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'Web 端 PV'])
                ->addColumn('pv_h5', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'H5 端 PV'])
                ->addColumn('pv_android', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'Android 端 PV'])
                ->addColumn('pv_ios', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'iOS 端 PV'])
                ->addColumn('pv_other', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '其它/未知端 PV'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行汇总更新时间'])
                ->create();
        }
        if (!$this->hasTable('analytics_day_dim')) {
            $this->table('analytics_day_dim', ['id' => false, 'primary_key' => ['stat_date', 'dim_type', 'dim_key'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-按日多维切片（v10 代理键去掉）'])
                ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '统计日（站点时区自然日）'])
                ->addColumn('dim_type', 'string', ['limit' => 32, 'null' => false, 'comment' => '维度类型，如 channel/device/region'])
                ->addColumn('dim_key', 'string', ['limit' => 128, 'null' => false, 'comment' => '维度取值'])
                ->addColumn('pv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '页面浏览量'])
                ->addColumn('uv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '独立访客数'])
                ->addColumn('session_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话数'])
                ->addColumn('new_reg', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '新注册用户数'])
                ->addColumn('dau', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该切片下日活'])
                ->addColumn('order_paid_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已支付订单笔数'])
                ->addColumn('order_paid_amount', 'decimal', ['precision' => 14, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '已支付订单金额'])
                ->addColumn('ad_click', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '广告点击数'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行汇总更新时间'])
                ->addIndex(['dim_type', 'stat_date'], ['name' => 'idx_dim_type_date'])
                ->create();
        }
        if (!$this->hasTable('analytics_hour_dim')) {
            $this->table('analytics_hour_dim', ['id' => false, 'primary_key' => ['stat_hour', 'dim_type', 'dim_key'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-按小时多维'])
                ->addColumn('stat_hour', 'datetime', ['null' => false, 'comment' => '整点时间，如 2026-04-15 08:00:00'])
                ->addColumn('dim_type', 'string', ['limit' => 32, 'null' => false, 'default' => 'all', 'comment' => '维度类型，all=全站'])
                ->addColumn('dim_key', 'string', ['limit' => 128, 'null' => false, 'default' => '', 'comment' => '维度取值'])
                ->addColumn('pv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '页面浏览量'])
                ->addColumn('uv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '独立访客数'])
                ->addColumn('session_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话数'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行汇总更新时间'])
                ->addIndex(['stat_hour'], ['name' => 'idx_hour'])
                ->create();
        }
        if (!$this->hasTable('analytics_content_day')) {
            $this->table('analytics_content_day', ['id' => false, 'primary_key' => ['stat_date', 'mid', 'rid'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-内容按日效果'])
                ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '统计日（站点时区自然日）'])
                ->addColumn('mid', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '内容模块 1=vod 2=art 12=manga'])
                ->addColumn('rid', 'integer', ['signed' => false, 'null' => false, 'comment' => '内容 ID'])
                ->addColumn('type_id', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容分类 ID，冗余便于按类分析'])
                ->addColumn('view_pv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容页浏览量'])
                ->addColumn('view_uv', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容页独立访客数'])
                ->addColumn('play_or_read_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '播放/阅读次数'])
                ->addColumn('avg_stay_ms', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '平均停留毫秒'])
                ->addColumn('bounce_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '仅访问该内容即离开的会话数'])
                ->addColumn('collect_add', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日新增收藏数'])
                ->addColumn('want_add', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日新增想看数'])
                ->addColumn('order_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关联订单笔数（付费转化）'])
                ->addColumn('order_amount', 'decimal', ['precision' => 14, 'scale' => 2, 'signed' => false, 'null' => false, 'default' => '0.00', 'comment' => '关联订单金额'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行汇总更新时间'])
                ->addIndex(['stat_date', 'type_id'], ['name' => 'idx_date_type'])
                ->addIndex(['stat_date', 'view_pv'], ['name' => 'idx_hot'])
                ->create();
        }
        if (!$this->hasTable('analytics_retention_cohort')) {
            $this->table('analytics_retention_cohort', ['id' => false, 'primary_key' => ['cohort_date', 'cohort_type', 'return_day'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '运营统计-留存 cohort'])
                ->addColumn('cohort_date', 'date', ['null' => false, 'comment' => 'cohort 基准日（常用注册日）'])
                ->addColumn('cohort_type', 'string', ['limit' => 16, 'null' => false, 'default' => 'register', 'comment' => 'cohort 类型 register/first_play 等'])
                ->addColumn('return_day', 'smallinteger', ['signed' => false, 'null' => false, 'comment' => '回访间隔天数 0=当日 1=次日'])
                ->addColumn('user_cnt', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该间隔日仍活跃的用户数'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行汇总更新时间'])
                ->create();
        }
        if (!$this->hasTable('monitor_metric_min')) {
            $this->table('monitor_metric_min', ['id' => false, 'primary_key' => ['metric_key', 'stat_min'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-分钟级时序指标'])
                ->addColumn('metric_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '指标键，含维度，如 sys.cpu.pct'])
                ->addColumn('stat_min', 'datetime', ['null' => false, 'comment' => '分钟起点'])
                ->addColumn('metric_type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '1=gauge 2=counter'])
                ->addColumn('metric_value', 'decimal', ['precision' => 18, 'scale' => 4, 'null' => false, 'default' => '0.0000', 'comment' => '该分钟的指标值'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
                ->addIndex(['stat_min'], ['name' => 'idx_min'])
                ->create();
        }
        if (!$this->hasTable('monitor_metric_hour')) {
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
        }
        if (!$this->hasTable('monitor_alert_rule')) {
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
        }
        if (!$this->hasTable('monitor_alert_event')) {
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
            // 原建表迁移 20260910000015 在 create() 之后补的生成列与唯一键，一并恢复
            $this->execute('ALTER TABLE `monitor_alert_event` ADD COLUMN `end_key`         datetime     GENERATED ALWAYS AS (IFNULL(`end_at`,\'1970-01-01 00:00:00\')) STORED COMMENT \'把 NULL 折成哨兵值，使「同指纹只允许一个活跃事件」可由唯一键强制\' AFTER `end_at`, ADD UNIQUE KEY `uk_active` (`fingerprint`,`end_key`)');
        }
        if (!$this->hasTable('monitor_state')) {
            $this->table('monitor_state', ['id' => false, 'primary_key' => 'state_key', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '监控-运行期状态（cron 心跳/基准/pending）'])
                ->addColumn('state_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '状态键'])
                ->addColumn('state_num', 'biginteger', ['null' => false, 'default' => 0, 'comment' => '数值槽，用于原子 CAS'])
                ->addColumn('state_val', 'json', ['null' => true, 'default' => null, 'comment' => '文本槽'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
                ->create();
        }
        if (!$this->hasTable('monitor_abnormal_access')) {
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
        }
        if (!$this->hasTable('malicious_domain')) {
            $this->table('malicious_domain', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '恶意域名黑名单'])
                ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
                ->addColumn('domain', 'string', ['limit' => 190, 'null' => false, 'default' => '', 'comment' => '恶意域名或特征串'])
                ->addColumn('type', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '1域名 2IP 3JS特征'])
                ->addColumn('status', 'tinyinteger', ['null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用'])
                ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '备注'])
                ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '加入时间'])
                ->addIndex(['domain'], ['name' => 'uk_domain', 'unique' => true])
                ->create();
        }
    }
}
