<?php

declare(strict_types=1);

namespace plugin\demo_second;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;

/**
 * 阶段 18「插件体系」计划任务包 18A 交付的测试夹具插件（不是任何真实
 * 产品功能，见 `PluginRegistry` 类文档）。唯一作用：与 `plugin\demo\
 * DemoPlugin` 监听同一个钩子点，且在 `PluginRegistry::PLUGINS` 里排在
 * `demo` 之后——用于验证 `HookDispatcher` 的耗时预算耗尽后，排在后面
 * 的插件会被跳过、不再调用（验收标准 7）。没有任何真实迁移或配置。
 */
final class DemoSecondPlugin implements PluginInterface
{
    /** 仅供测试：每次 handle() 被真正调用都会自增。 */
    public static int $callCount = 0;

    public static function resetTestState(): void
    {
        self::$callCount = 0;
    }

    public function slug(): string
    {
        return 'demo-second';
    }

    public function name(): string
    {
        return '18A 预算测试夹具（demo-second）';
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
        return [PluginRegistry::HOOK_USER_AFTER_REGISTER];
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
        self::$callCount++;

        return null;
    }
}
