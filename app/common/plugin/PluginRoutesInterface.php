<?php

declare(strict_types=1);

namespace app\common\plugin;

/**
 * 插件前台路由与域名绑定（，对应 v10 fastadmin-addons 插件 config 的 `rewrite`/`domain`，
 * `src/common.php:45-75、229-247`）。可选接口：只有需要对外地址的插件才实现，`PluginInterface` 不变。
 *
 * 启用时由 `PluginRouteService::validate()` 校验，web 路由加载时由 `PluginRouteService::register()` 按库里的启用状态注册，
 * 不写本地文件。规则见 `docs/contracts/plugin.md`「插件前台路由与域名」。
 *
 * 市场插件在 `manifest.json` 里用数据形式声明同样的 `routes`/`domain`（结构校验不执行代码），安装/启用时
 * `PluginRouteService` 仍按本接口的 `routes()`/`domain()` 做形状、冲突与清单一致性复核（manifest 必须与代码一致，
 * 否则 `plugin_manifest_mismatch`），通过后把声明写进 `plugin.routes_snapshot` 供注册期读取；市场包只在路由命中时加载。
 */
interface PluginRoutesInterface
{
    /**
     * 前台路由。`method` 只认 `GET`/`POST`；`path` 以 `/` 开头，可含 ThinkPHP 变量段 `:name`；
     * `handler` 为 `[类名, 方法名]`，类必须在插件自身命名空间内，方法收 `think\Request`、返回 `think\Response` 或字符串。
     *
     * @return list<array{method: string, path: string, handler: array{0: class-string, 1: string}}>
     */
    public function routes(): array;

    /**
     * 绑定的域名（v10 `domain`）；非 null 时本插件的路由只注册在该域名下，且只在 `site.plugin_domain_deploy=true` 时生效，
     * 不参与核心路径冲突检测（该域名下的请求全部交给插件）。
     */
    public function domain(): ?string;
}
