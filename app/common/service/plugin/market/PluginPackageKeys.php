<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

/**
 * 市场插件包在对象存储里的 key 命名约定（阶段 19「插件在线安装」计划
 * 任务包 PLG-1，设计文档第 3.2 节）。
 *
 * 写法沿用 `app\common\service\template\TemplatePackageKeys` 的
 * "前缀/分段/文件名"风格，前缀固定 `plugins`。**刻意不设 `currentKey()`**
 * （与模板包不同）：`plugin` 表本身已经是强一致零缓存的版本指针
 * （`market_version` 列，`PluginManager`/`HookDispatcher` 一贯直查本表，
 * 没有 Valkey 缓存），不需要在对象存储里再放一份 `current.json` 当指针，
 * 避免两处指针不一致的问题。也不设 `historyEditKey()`——插件不支持
 * 在线编辑，`history/{timestamp}.json` 只记录安装/发布事件本身
 * （见 {@see historyKey()}），不是"编辑前快照"。
 *
 * `{slug}` 必须先经 {@see isValidSlug()} 校验（市场插件 slug 只允许
 * `[a-z0-9_]`，不含连字符，理由见该方法），`{version}` 固定为
 * `date('YmdHis')`（{@see isValidVersion()}），`{relpath}` 必须先经路径
 * 安全校验（见 `PluginFilePathGuard::isSafeRelpath()`）——key 拼接方法本身
 * 不重复校验、只负责拼接，调用方有责任在拼 key 之前先过白名单。
 */
final class PluginPackageKeys
{
    private const PREFIX = 'plugins';

    /**
     * 市场插件 slug 白名单。比内置插件的 `[a-z0-9_-]` 更严：不允许连字符。
     * 类名命名空间段只能用下划线，`demo-x` 与 `demo_x` 会映射到同一个
     * `plugin_market\demo_x\` 命名空间，市场插件必须从源头杜绝这种撞车。
     */
    private const SLUG_PATTERN = '/^[a-z][a-z0-9_]{0,31}\z/';

    /**
     * 版本号严格等于 `date('YmdHis')` 的 14 位数字（设计文档 3.2 节；
     * `plugin.market_version` 是 varchar(20)，14 位在其内）。它同时是本地缓存
     * 目录名和对象存储 key 的一段，不放宽到任意字符串是为了让这一段天然
     * 不可能含路径分隔符或 `.tmp-`/`.del-` 这类内部标记。
     */
    private const VERSION_PATTERN = '/^\d{14}\z/';

    private function __construct()
    {
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match(self::SLUG_PATTERN, $slug) === 1;
    }

    public static function isValidVersion(string $version): bool
    {
        return preg_match(self::VERSION_PATTERN, $version) === 1;
    }

    /** 某个版本的文件清单（manifest，见设计文档 3.2 节 JSON 结构）。 */
    public static function manifestKey(string $slug, string $version): string
    {
        return self::PREFIX . "/{$slug}/manifest/{$version}.json";
    }

    /** 某个版本下具体一个文件的实体。 */
    public static function fileKey(string $slug, string $version, string $relpath): string
    {
        return self::PREFIX . "/{$slug}/files/{$version}/{$relpath}";
    }

    /** 安装/发布事件记录：`history/{timestamp}.json`。 */
    public static function historyKey(string $slug, string $timestamp): string
    {
        return self::PREFIX . "/{$slug}/history/{$timestamp}.json";
    }

    public static function provenanceKey(string $slug, string $version): string
    {
        return self::PREFIX . "/{$slug}/provenance/{$version}.json";
    }

    /**
     * 列出某个插件全部对象存储 key 时用的公共前缀（本地缓存自愈/清理
     * 扫描时复用，避免各处各写一份字符串拼接）。
     */
    public static function dirPrefix(string $slug): string
    {
        return self::PREFIX . "/{$slug}";
    }

    public static function topPrefix(): string
    {
        return self::PREFIX;
    }
}
