<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `stat_session` 新增 `region_code`。
 *
 * 只存 `IpRegionService::PROVINCES` 的两位省份简码（`GD`/`BJ`……），**不存原始 IP**；空串 = 未解析
 * （开关 `analytics.track_region` 关闭、IP 非法/内网/库外）。默认空串，且默认值等于改造前的隐含状态——
 * 库里已有会话与关闭开关时新写入的会话都读到空串，改造前的所有读取方行为零变化。
 * 与 `first_source`/`device_category`/`ip_truncated` 同一语义：以首次触达为准，之后的重复触达不覆盖
 * （见 `StatSessionFlusher`）。
 *
 * 可逆、幂等：up/down 各自先判表与列是否存在。
 */
final class AddRegionCodeToStatSession extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('stat_session')) {
            return;
        }

        $table = $this->table('stat_session');
        if (!$table->hasColumn('region_code')) {
            $table->addColumn('region_code', 'string', ['limit' => 8, 'null' => false, 'default' => '', 'after' => 'ip_truncated', 'comment' => '来源 IP 归属省份简码（IpRegionService::PROVINCES 的键），空=未解析/未开启 analytics.track_region；不存原始 IP'])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('stat_session')) {
            return;
        }

        $table = $this->table('stat_session');
        if ($table->hasColumn('region_code')) {
            $table->removeColumn('region_code')->update();
        }
    }
}
