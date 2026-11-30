<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 18A 参考插件（`plugin\demo\DemoPlugin`）的示例数据表，只用于验证
 * `PluginMigrationRunner`/`PluginManager` 的安装/卸载/迁移三连
 * （验收标准 5/13），不是任何真实业务数据。
 *
 * 版本号只需要在这个插件自己的迁移目录内唯一（`PluginMigrationRunner`
 * 为每个插件单独维护一张 `plugin_<slug>_migrations` 版本表，见该类
 * 文档），不需要与核心 `database/migrations` 或其它插件的版本号协调。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreatePluginDemoNoteTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_demo_note', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '18A 参考插件 demo 的示例数据表'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('note', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '示例内容，无实际业务含义'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->create();
    }
}
