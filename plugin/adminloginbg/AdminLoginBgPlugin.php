<?php

declare(strict_types=1);

namespace plugin\adminloginbg;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\service\plugin\adminloginbg\AdminLoginBgQueryService;

/**
 * 后台登录背景插件（阶段 18「插件体系」计划任务包 18B）：`admin.
 * login_page.data` 钩子（`PluginRegistry::HOOK_ADMIN_LOGIN_PAGE_DATA`）的
 * 第一个真实消费者。
 *
 * 只监听这一个钩子点，`handle()` 把 `AdminLoginBgQueryService::present()`
 * 算出的背景图数据放进 `ext.adminloginbg` 键（同一份数据也是
 * `GET /api/admin-login-bg` 的响应体，两处共用一份查询逻辑，不重复实现
 * 随机/轮播策略）。按钩子点契约（`docs/contracts/plugin.md` 第 4 节）
 * 只能通过 `ext` 贡献数据，因此这里显式把入参里已有的 `ext` 与本插件的
 * 贡献做浅合并后再整体返回，不能只返回 `['ext' => ['adminloginbg' => ...]]`
 * 而丢弃其它插件已经写进 `ext` 的键——`HookDispatcher::filter()` 是对
 * 整个返回数组按顶层键 `array_merge`，`ext` 本身要靠插件自己维护追加语义。
 *
 * `PluginInterface` 实例由 `PluginRegistry::get()` 用 `new $class()` 直接
 * 构造（不经容器 DI，见该类文档），因此本类没有构造函数依赖，`handle()`
 * 内部按需用 `app()` 全局助手取 `AdminLoginBgQueryService`——与
 * `app/common/command/*.php` 里解析 Service 依赖的既有写法一致。
 */
final class AdminLoginBgPlugin implements PluginInterface
{
    public function slug(): string
    {
        return 'adminloginbg';
    }

    public function name(): string
    {
        return '后台登录背景';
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
        return [PluginRegistry::HOOK_ADMIN_LOGIN_PAGE_DATA];
    }

    /**
     * 随机/轮播策略配置（计划正文「18B」一节）：`mode` 决定
     * `AdminLoginBgQueryService::present()` 是随机抽 1 张还是把全部启用图片
     * 按 `sort` 顺序整批返回（前端据此自行轮播，本插件不做定时推送）；
     * `interval_seconds` 只是给前端的轮播间隔提示，本插件自身不用它做任何
     * 判断。两个字段类型都落在 `PluginRegistry::CONFIG_FIELD_TYPES` 词汇表
     * 内（`enum`/`int`）。
     *
     * （照 v10 `addons/adminloginbg`）：`source` 选图源——`upload`（已上传的图片，出厂）或
     * `wallpaper`（v10 的外部壁纸站）；`mode` 加 `daily`（同一天固定一张，`date('Ymd') % N`）。
     */
    public function configFields(): array
    {
        return [
            'source' => [
                'type'    => 'enum',
                'default' => 'upload',
                'public'  => true,
                'options' => ['upload', 'wallpaper'],
            ],
            'mode' => [
                'type'    => 'enum',
                'default' => 'random',
                'public'  => true,
                'options' => ['random', 'carousel', 'daily'],
            ],
            'interval_seconds' => [
                'type'    => 'int',
                'default' => 5,
                'public'  => true,
                'min'     => 1,
                'max'     => 3600,
            ],
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|null
    {
        if ($hookPoint !== PluginRegistry::HOOK_ADMIN_LOGIN_PAGE_DATA) {
            return null;
        }

        $existingExt = is_array($payload['ext'] ?? null) ? $payload['ext'] : [];
        $data        = app(AdminLoginBgQueryService::class)->present();

        return ['ext' => array_merge($existingExt, ['adminloginbg' => $data])];
    }
}
