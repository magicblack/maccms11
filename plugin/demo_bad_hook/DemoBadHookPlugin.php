<?php

declare(strict_types=1);

namespace plugin\demo_bad_hook;

use app\common\plugin\PluginInterface;

/**
 * 阶段 18「插件体系」计划任务包 18A 交付的测试夹具插件（不是任何真实
 * 产品功能，见 `PluginRegistry` 类文档）。`hooks()` 故意声明一个不在
 * `PluginRegistry::hookPoints()` 白名单内的钩子名，专门用于验证
 * `PluginManager::install()` 会在写入 `plugin` 表之前拒绝安装
 * （422 `plugin_unknown_hook`，验收标准 6）。永远不会真正执行到迁移
 * 那一步，`migrationsPath()` 指向的目录始终为空。
 */
final class DemoBadHookPlugin implements PluginInterface
{
    public function slug(): string
    {
        return 'demo-bad-hook';
    }

    public function name(): string
    {
        return '18A 未知钩子测试夹具（demo-bad-hook）';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'cmsai';
    }

    public function hooks(): array
    {
        return ['nonexistent.hook.point'];
    }

    public function configFields(): array
    {
        return [];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|false|null
    {
        return null;
    }
}
