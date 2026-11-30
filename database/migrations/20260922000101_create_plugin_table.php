<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 插件生命周期台账（阶段 18「插件体系」计划任务包 18A「插件运行时」，
 * 取舍 1/2/3）。
 *
 * 本表**只记录生命周期状态**，不记录插件代码本身——插件随镜像发布
 * （取舍 3，`app\common\plugin\PluginRegistry` 是代码级静态注册表），
 * 这张表只回答「哪些已注册插件当前处于什么状态」。`slug` 是插件唯一
 * 标识（对应 `PluginInterface::slug()`），一经发布不得改名。
 *
 * `status`：0 未安装、1 已安装、2 已启用（三态，见计划正文）。
 * `hooks_snapshot`：安装/启用变更那一刻 `PluginInterface::hooks()` 的
 * JSON 快照，供审计核对「当时声明监听了哪些钩子」，不是运行时读取的
 * 数据源（运行时钩子分发仍然实时调用 `hooks()`）。
 * `installed_at`：首次安装成功的时间，卸载不清空、重装不更新（保留
 * 「这个插件最初是什么时候装上的」这个事实）。
 * `updated_at`：任何一次生命周期动作（安装/卸载/启用/禁用）都会更新。
 *
 * 卸载默认只把 `status` 改回 0，不删除本表这一行、也不回滚该插件的
 * 迁移（取舍 1：默认保留数据表）；只有显式带删数据确认标志时，
 * `PluginManager::uninstall()` 才会回滚该插件的迁移（见该类文档）。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreatePluginTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '插件生命周期台账（阶段18A）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('slug', 'string', ['limit' => 64, 'null' => false, 'comment' => '插件唯一标识，对应 PluginInterface::slug()'])
            ->addColumn('name', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '插件名称快照'])
            ->addColumn('version', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '插件版本号快照'])
            ->addColumn('author', 'string', ['limit' => 100, 'null' => false, 'default' => '', 'comment' => '插件作者快照'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0未安装 1已安装 2已启用'])
            ->addColumn('hooks_snapshot', 'text', ['null' => false, 'comment' => '安装/启用变更时 hooks() 的 JSON 快照，审计用'])
            ->addColumn('installed_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '首次安装成功时间，卸载/重装不变'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最近一次生命周期动作时间'])
            ->addIndex(['slug'], ['name' => 'uk_plugin_slug', 'unique' => true])
            ->create();
    }
}
