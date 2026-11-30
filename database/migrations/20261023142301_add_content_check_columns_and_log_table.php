<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：资源检测日志与启停。
 *
 * - vod/art/manga 补 check_state / check_reason / check_time（照 v10 ContentCheck 列）
 * - content_check_log 表替代 v10 本地 data/content_check_log/*.log（集群无状态）
 *
 * 可逆、幂等：up 逐列判 hasColumn、表判 hasTable 再加，down 判存在再删（重复执行不报错，见 MigrationRunIssue840Test）。
 */
final class AddContentCheckColumnsAndLogTable extends Migrator
{
    private const MODULES = ['vod', 'art', 'manga'];

    public function up(): void
    {
        foreach (self::MODULES as $module) {
            $table = $this->table($module);
            if (!$table->hasColumn('check_state')) {
                $table->addColumn('check_state', 'tinyinteger', [
                    'signed'  => false,
                    'null'    => false,
                    'default' => 0,
                    'comment' => '资源检测 0未检测 1正常 2失败 3已自动停用 4管理员停用',
                ]);
            }
            if (!$table->hasColumn('check_reason')) {
                $table->addColumn('check_reason', 'string', [
                    'limit'   => 255,
                    'null'    => false,
                    'default' => '',
                    'comment' => '资源检测原因',
                ]);
            }
            if (!$table->hasColumn('check_time')) {
                $table->addColumn('check_time', 'integer', [
                    'signed'  => false,
                    'null'    => false,
                    'default' => 0,
                    'comment' => '资源检测时间（unix）',
                ]);
            }
            if (!$table->hasIndexByName('idx_' . $module . '_check_state')) {
                $table->addIndex(['check_state'], ['name' => 'idx_' . $module . '_check_state']);
            }
            $table->update();
        }

        if ($this->hasTable('content_check_log')) {
            return;
        }
        $this->table('content_check_log', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => '内容资源检测日志（替代 v10 本地 log 文件）',
        ])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '日志 ID'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '写入时间'])
            ->addColumn('module', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => 'vod/art/manga'])
            ->addColumn('content_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '内容 ID'])
            ->addColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '内容名称快照'])
            ->addColumn('kind', 'string', ['limit' => 32, 'null' => false, 'default' => '', 'comment' => 'summary/fail/partial/disable/admin_disable/enable/recollect'])
            ->addColumn('result', 'string', ['limit' => 16, 'null' => false, 'default' => '', 'comment' => 'ok/fail/...'])
            ->addColumn('msg', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '说明'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->addIndex(['module', 'content_id', 'created_at'], ['name' => 'idx_module_content'])
            ->addIndex(['kind', 'created_at'], ['name' => 'idx_kind_created'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('content_check_log')) {
            $this->table('content_check_log')->drop()->save();
        }
        foreach (self::MODULES as $module) {
            $table = $this->table($module);
            if ($table->hasIndexByName('idx_' . $module . '_check_state')) {
                $table->removeIndexByName('idx_' . $module . '_check_state');
            }
            foreach (['check_time', 'check_reason', 'check_state'] as $column) {
                if ($table->hasColumn($column)) {
                    $table->removeColumn($column);
                }
            }
            $table->update();
        }
    }
}
