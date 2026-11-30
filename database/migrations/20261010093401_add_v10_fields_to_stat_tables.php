<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 运营统计三张明细表补 v10 采集字段（，v10 `install/sql/install.sql:1427-1503` 的
 * `mac_analytics_session`/`mac_analytics_pageview`/`mac_analytics_event`）。列名、宽度沿用 v10，映射见
 * 。全部 `NOT NULL` 带默认值，库里已有行读到空串/0，
 * 与改动前「没有这一维」的读取结果一致。
 *
 * 可逆、幂等：up/down 逐列、逐索引先判是否存在。
 */
final class AddV10FieldsToStatTables extends Migrator
{
    /**
     * @return array<string, array{columns: array<string, array{0: string, 1: array<string, mixed>}>, indexes: array<string, array<int, string>>}>
     */
    private static function spec(): array
    {
        $str = static fn (int $limit, string $comment): array => ['string', ['limit' => $limit, 'null' => false, 'default' => '', 'comment' => $comment]];
        $int = static fn (string $comment): array => ['integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => $comment]];

        return [
            'stat_session' => [
                'columns' => [
                    'visitor_id'   => $str(64, '匿名访客标识（Cookie mac_ana_vid，v10 同名）'),
                    'user_id'      => $int('会员 id，游客 0；会话中途登录时补上'),
                    'device_type'  => $str(16, 'v10 设备类型 web/h5/android/ios（AnalyticsUa::device）'),
                    'os'           => $str(32, '操作系统（AnalyticsUa::os）'),
                    'browser'      => $str(32, '浏览器（AnalyticsUa::browser）'),
                    'app_version'  => $str(32, '客户端版本（v10 api.php/analytics/session 上报）'),
                    'entry_path'   => $str(512, '落地路径（会话第一条浏览）'),
                    'exit_path'    => $str(512, '离开前最后路径（会话最后一条浏览）'),
                    'page_count'   => ['smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会话浏览数']],
                    'duration_sec' => $int('会话时长秒（ended_at - started_at）'),
                    'is_bounce'    => ['boolean', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '跳出会话（浏览数 <= 1）']],
                ],
                'indexes' => [
                    'idx_user'           => ['user_id'],
                    'idx_visitor'        => ['visitor_id'],
                    'idx_device_started' => ['device_type', 'started_at'],
                ],
            ],
            'stat_pv' => [
                'columns' => [
                    'visitor_id'   => $str(64, '匿名访客标识'),
                    'user_id'      => $int('会员 id，游客 0'),
                    'type_id'      => $int('分类 id（详情/播放/下载页为内容所属分类，列表页为该分类），0=非分类相关页'),
                    'stay_ms'      => $int('停留毫秒（离开页 page_leave 回填，上限 86400000）'),
                    'prev_path'    => $str(512, '同会话上一条浏览的路径'),
                    'referer_host' => $str(255, '来源域名'),
                ],
                'indexes' => [
                    'idx_type_created' => ['type_id', 'created_at'],
                ],
            ],
            'stat_event' => [
                'columns' => [
                    'visitor_id'  => $str(64, '匿名访客标识'),
                    'user_id'     => $int('会员 id，游客 0'),
                    'device_type' => $str(16, 'v10 设备类型 web/h5/android/ios'),
                    'region_code' => $str(16, '来源省份简码（analytics.track_region 打开时）'),
                    'mid'         => ['smallinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容模块号，0=非内容事件']],
                    'rid'         => $int('内容 id'),
                ],
                'indexes' => [
                    'idx_user_created' => ['user_id', 'created_at'],
                ],
            ],
        ];
    }

    public function up(): void
    {
        foreach (self::spec() as $name => $spec) {
            if (!$this->hasTable($name)) {
                continue;
            }
            $table = $this->table($name);
            foreach ($spec['columns'] as $column => [$type, $options]) {
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, $type, $options);
                }
            }
            $table->update();

            $table = $this->table($name);
            foreach ($spec['indexes'] as $index => $columns) {
                if (!$table->hasIndexByName($index)) {
                    $table->addIndex($columns, ['name' => $index]);
                }
            }
            $table->update();
        }
    }

    public function down(): void
    {
        foreach (self::spec() as $name => $spec) {
            if (!$this->hasTable($name)) {
                continue;
            }
            $table = $this->table($name);
            foreach (array_keys($spec['indexes']) as $index) {
                if ($table->hasIndexByName($index)) {
                    $table->removeIndexByName($index);
                }
            }
            $table->update();

            $table = $this->table($name);
            foreach (array_keys($spec['columns']) as $column) {
                if ($table->hasColumn($column)) {
                    $table->removeColumn($column);
                }
            }
            $table->update();
        }
    }
}
