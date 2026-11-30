<?php

declare(strict_types=1);

namespace app\common\plugin;

/**
 * 插件生命周期回调。可选接口：不实现的插件行为与之前完全一致。
 *
 * - `afterEnable()`：{@see PluginManager::enable()} 把状态落成「已启用」之后调用（v10 `Mpt::enable()` 在这里登记播放器条目）。
 * - `beforeUninstall()`：{@see PluginManager::uninstall()} 动数据（`$dropData` 时回滚插件迁移）之前调用，插件在这里回收只有它自己认得的资源
 *   （v10 `Mpt::uninstall()` 在 DROP 任务表前回收孤立成片，表一没就再也认不出它们）。抛异常则卸载中止、状态不变。
 */
interface PluginLifecycleInterface
{
    public function afterEnable(): void;

    public function beforeUninstall(bool $dropData): void;
}
