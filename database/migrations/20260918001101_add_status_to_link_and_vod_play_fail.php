<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 12「后台管理全集」计划任务包 12C「友情链接 + 播放失败反馈」。
 *
 * `link` 表（`database/migrations/20260910000007_..._live_tables.php` 第
 * 304 行）建表时没有"启用/禁用"列，计划要求友情链接支持启用禁用，补
 * `status`（tinyint unsigned，0=禁用 1=启用，默认 1 兼容既有数据）。
 *
 * `vod_play_fail` 表（`database/migrations/20260910000004_create_vod_tables.php`
 * 第 200 行）只有累加计数列，没有"处理状态"列，`PUT
 * /admin/play-fails/:id/status` 需要落到一个真实列，补 `status`
 * （tinyint unsigned，0=未处理 1=已处理，默认 0）。加索引 `idx_status`
 * 供后台按状态筛选与批量清理使用（该表随线路数量增长，量级比 `link`
 * 大得多，值得建索引；`link` 是站长手工维护的极小字典表，不加）。
 *
 * 两处都是单纯 ADD COLUMN（`vod_play_fail` 额外 ADD INDEX），Phinx
 * `change()` 能自动生成对称的逆向操作（DROP INDEX 在前、DROP COLUMN 在
 * 后），不需要手写 down() 里的冲突检查。
 */
final class AddStatusToLinkAndVodPlayFail extends Migrator
{
    public function change(): void
    {
        $this->table('link')
            ->addColumn('status', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 1,
                'comment' => '状态 0=禁用 1=启用',
                'after'   => 'logo',
            ])
            ->update();

        $this->table('vod_play_fail')
            ->addColumn('status', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'comment' => '处理状态 0=未处理 1=已处理',
                'after'   => 'last_fail_ip',
            ])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->update();
    }
}
