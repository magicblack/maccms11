<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `plugin` 表补市场插件的路由快照。
 *
 * `routes_snapshot` 存 `{"domain": "<小写域名或 null>", "routes": [...]}` 的 JSON：安装/启用市场插件时按包内声明写入，
 * `PluginRouteService::register()` 只读这份快照注册路由（不读对象存储），命中后由路由闭包按需加载市场包。
 * 内置插件不写（注册表内存读取），所以列可空；旧行与不声明路由的市场插件保持 NULL。
 *
 * 可逆、幂等：up/down 先判列是否存在。
 */
final class AddRoutesSnapshotToPluginTable extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('plugin')) {
            return;
        }
        $table = $this->table('plugin');
        if (!$table->hasColumn('routes_snapshot')) {
            $table->addColumn('routes_snapshot', 'text', [
                'null'    => true,
                'default' => null,
                'after'   => 'hooks_snapshot',
                'comment' => '安装/启用时 routes()/domain() 的 JSON 快照，供前台路由注册读取',
            ])->update();
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('plugin')) {
            return;
        }
        $table = $this->table('plugin');
        if ($table->hasColumn('routes_snapshot')) {
            $table->removeColumn('routes_snapshot')->update();
        }
    }
}
