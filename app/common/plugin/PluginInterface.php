<?php

declare(strict_types=1);

namespace app\common\plugin;

/**
 * 插件接口（阶段 18「插件体系」计划任务包 18A，取舍 2/3/5）。
 *
 * 插件代码随镜像发布，不支持在线安装、不从远端拉取、不解压上传包执行
 * （取舍 3）——本接口只声明插件的静态元信息与钩子处理逻辑，谁在什么时候
 * 被"安装/卸载/启用/禁用"是 `plugin` 表记录的运行时状态，由
 * `PluginManager` 编排；接口本身不含任何生命周期方法。
 */
interface PluginInterface
{
    /**
     * 插件唯一标识（snake_case 或 kebab-case），一经发布不得改名——同一个
     * 值同时用作 `ConfigService` 的配置 scope 后缀（`plugin.<slug>`）与
     * 迁移版本表前缀（`plugin_<slug>_migrations`），改名等于让这两处都
     * 失联历史数据。
     */
    public function slug(): string;

    public function name(): string;

    public function version(): string;

    public function author(): string;

    /**
     * 本插件监听的钩子点集合，元素必须是 `PluginRegistry::hookPoints()`
     * 已声明的钩子点常量值之一。声明了未知钩子点会在
     * `PluginManager::install()` 时被拒绝（422 `plugin_unknown_hook`，
     * 且不写 `plugin` 表，见该类文档）。
     *
     * @return array<int, string>
     */
    public function hooks(): array;

    /**
     * 插件自己的配置字段定义，形状与 `ConfigService` 内置 scope 的字段
     * 定义完全一致：`type` 限定在 {string,int,bool,string_list,url,enum,type_id}
     * 之内（`PluginRegistry` 在首次取用该插件实例时会校验，未知
     * type 直接抛异常，不静默忽略），敏感字段标 `secret => true`（走既有
     * `SecretMask`，回显掩码、占位串提交视为未修改）。`type_id` 为分类 ID
     * 选择器（非负整数，0=未选）；可选 `mid` 只进 schema、不参与存盘。
     *
     * `ConfigService` 会把 scope `plugin.<slug>` 的读写请求转发到这里
     * （取舍 5：插件配置走既有 `ConfigService`，scope 名为
     * `plugin.<slug>`，不新建配置表）。
     *
     * 可选展示键：`label`、`help`（字符串，或
     * `{语言: 文案}`），`option_labels`（`enum` 的 `{选项值: 字符串或语言映射}`），见 `PluginConfigSchemaService`。
     *
     * @return array<string, array{type: string, default: mixed, public: bool, max?: int, required?: bool, min?: int, mid?: int, multiple?: bool, max_items?: int, options?: array<int, string>, secret?: bool, label?: array<string, string>, help?: array<string, string>}>
     */
    public function configFields(): array;

    /**
     * 本插件迁移文件所在的绝对目录（目录本身必须存在，允许没有任何迁移
     * 文件）。`PluginManager` 用独立的版本表 `plugin_<slug>_migrations`
     * 记录这个目录下的迁移进度，与核心 `database/migrations`／核心
     * `migrations` 版本表完全隔离（取舍 1）。
     */
    public function migrationsPath(): string;

    /**
     * 钩子调用入口。`$hookPoint` 只会是本插件 `hooks()` 声明过的值之一；
     * `$payload` 的形状与可写回的字段按钩子点各自约定，见
     * `docs/contracts/plugin.md`。
     *
     * 返回值约定（由 `HookDispatcher` 与各钩子点调用方共同遵守，
     * `HookDispatcher` 本身不假设具体字段语义）：
     * - `null`：本次不贡献任何数据，等同不监听这次调用。
     * - `array`：本插件贡献/修改的数据，具体如何并入由钩子点的调用方
     *   决定（可能是整体合并、可能只取白名单字段、可能按插件 slug 分桶）。
     * - `false`：仅对 `PluginRegistry::HOOK_SSE_BEFORE_PUBLISH` 有效，
     *   表示"丢弃这次 SSE 事件"；其余钩子点返回 `false` 与返回 `null`
     *   等价。
     *
     * 抛出异常：非阻断式钩子点（目前七个钩子点全部是非阻断式，见
     * `PluginRegistry::isBlockingHookPoint()`）抛出的异常会被
     * `HookDispatcher` 捕获、只记日志，不影响主流程；阻断式钩子点抛出的
     * 异常会向上传播，让主流程失败。
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|false|null
     */
    public function handle(string $hookPoint, array $payload): array|false|null;
}
