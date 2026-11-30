<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：资源检测每日探测的游标与防重入锁（替代 v10 `data/content_check_log/.cursor.json` 与 `.run.lock`，集群无状态）。
 *
 * 恒一行（`id=1`）：`cursor` 存 v10 同款 `{date, idx, last_id, done, stat}`，`locked_until` 是租约锁（条件更新抢锁，到期自动释放，
 * 进程被杀不会永久卡死）。可逆、幂等：up 判 hasTable 再建、判行存在再插，down 判存在再删。
 */
final class CreateContentCheckRunTable extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('content_check_run')) {
            $this->table('content_check_run', [
                'id'          => false,
                'primary_key' => 'id',
                'engine'      => 'InnoDB',
                'collation'   => 'utf8mb4_0900_ai_ci',
                'comment'     => '资源检测每日探测游标与租约锁（恒一行）',
            ])
                ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'comment' => '固定为 1'])
                ->addColumn('cursor', 'json', ['null' => true, 'default' => null, 'comment' => '{date, idx, last_id, done, stat}'])
                ->addColumn('locked_until', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '租约锁到期时间（unix），0 表示未加锁'])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
                ->create();
        }

        $exists = $this->fetchRow('SELECT id FROM content_check_run WHERE id = 1');
        if ($exists === false) {
            $this->table('content_check_run')->insert([
                'id'           => 1,
                'cursor'       => null,
                'locked_until' => 0,
                'updated_at'   => date('Y-m-d H:i:s'),
            ])->saveData();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('content_check_run')) {
            $this->table('content_check_run')->drop()->save();
        }
    }
}
