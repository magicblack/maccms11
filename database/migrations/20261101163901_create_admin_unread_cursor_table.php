<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：后台未读提醒的读游标（替代 v10 `application/data/admin_unread.json`，集群无状态）。
 *
 * 每个管理员每类一行：`comment`/`gbook`/`report` 用 `last_id`（已读到的最大主键），`playfail` 用 `last_read_at`
 * （`vod_play_fail` 是累计统计表，同一线路再次失败只 UPSERT 同一行，按时间判）。
 * 可逆、幂等：up 判 hasTable 再建，down 判存在再删（重复执行不报错，见 MigrationRunIssue840Test）。
 */
final class CreateAdminUnreadCursorTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('admin_unread_cursor')) {
            return;
        }
        $this->table('admin_unread_cursor', [
            'id'          => false,
            'primary_key' => ['admin_id', 'kind'],
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => '后台未读提醒读游标（每管理员每类一行）',
        ])
            ->addColumn('admin_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '管理员 ID'])
            ->addColumn('kind', 'string', ['limit' => 16, 'null' => false, 'comment' => 'comment/gbook/report/playfail'])
            ->addColumn('last_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已读到的最大主键（comment/gbook/report）'])
            ->addColumn('last_read_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '已读时刻（playfail）'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('admin_unread_cursor')) {
            $this->table('admin_unread_cursor')->drop()->save();
        }
    }
}
