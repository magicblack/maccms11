<?php

declare(strict_types=1);

namespace app\common\service\template;

/**
 * 动态模板包在对象存储里的 key 命名约定（阶段 19「模板/主题管理」计划
 * 任务包 TPL-1，设计文档
 *  第 3.1 节）。
 *
 * 写法沿用 `app\common\service\seo\StaticObjectKeys`/`SitemapObjectKeys`
 * 的"前缀/分段/文件名"风格，前缀固定 `templates`，不做成可配置项——与
 * 站点级静态产物（`StaticObjectKeys::object_prefix`）不同，模板包不需要
 * "站长自定义前缀"这个自由度，设计文档已明确这一点。
 *
 * `{dir}` 必须先经 `app\common\service\TemplateListService::isValidName()`
 * 校验（`^[A-Za-z0-9_-]{1,60}$`），本类不重复校验、只负责拼接——调用方
 * 有责任在拼 key 之前先过白名单，同 `SitemapObjectKeys` 要求 `$domain`
 * 已经是 `DomainResolver` 产出的规范值这一前提。`{relpath}` 同理，必须先
 * 经 `TemplateFilePathGuard::isEditable()` 校验。
 */
final class TemplatePackageKeys
{
    private const PREFIX = 'templates';

    private function __construct()
    {
    }

    /** 已发布指针：`{"version": "...", "published_at": ...}`。 */
    public static function currentKey(string $dir): string
    {
        return self::PREFIX . "/{$dir}/current.json";
    }

    /** 某个版本的文件清单：`{relpath: {hash, size}}`。 */
    public static function manifestKey(string $dir, string $version): string
    {
        return self::PREFIX . "/{$dir}/manifest/{$version}.json";
    }

    /**
     * 模板市场安装出处：
     * `{catalog_item_id, name, catalog_version, admin_id, installed_at}`。
     */
    public static function provenanceKey(string $dir, string $version): string
    {
        return self::PREFIX . "/{$dir}/provenance/{$version}.json";
    }

    /** 某个版本下具体一个文件的实体。 */
    public static function fileKey(string $dir, string $version, string $relpath): string
    {
        return self::PREFIX . "/{$dir}/files/{$version}/{$relpath}";
    }

    /**
     * 在线编辑保存前的旧内容快照（设计文档 3.1/3.2 节：`history/edits/
     * {timestamp}_{relpath摘要}.{ext}`）。`$relpath` 本身可能含 `/`，不能
     * 直接拼进单层文件名，取其短哈希摘要；`$ext` 保留原始扩展名，方便
     * 人工用对象存储控制台直接预览快照内容。
     */
    public static function historyEditKey(string $dir, string $timestamp, string $relpath, string $ext): string
    {
        $digest = substr(sha1($relpath), 0, 16);

        return self::PREFIX . "/{$dir}/history/edits/{$timestamp}_{$digest}.{$ext}";
    }

    /** 可视化设计器草稿配置。 */
    public static function draftKey(string $dir): string
    {
        return self::PREFIX . "/{$dir}/draft.json";
    }

    /** 可视化设计器已发布配置（v10 `published.json` 的对应物，）。 */
    public static function publishedKey(string $dir): string
    {
        return self::PREFIX . "/{$dir}/published.json";
    }

    /**
     * 可视化设计器发布快照。
     * `$ts` 是 17 位 `YmdHis`+毫秒，由调用方保证格式；与 `history/edits/`（在线编辑
     * 旧内容快照）同处一个前缀，列表时只认 `^\d{17}\.json$` 的直接子项。
     */
    public static function designHistoryKey(string $dir, string $ts): string
    {
        return self::PREFIX . "/{$dir}/history/{$ts}.json";
    }

    public static function designHistoryPrefix(string $dir): string
    {
        return self::PREFIX . "/{$dir}/history/";
    }

    /**
     * 列出某个模板包全部对象存储 key 时用的公共前缀（`DynamicTemplatePackCache`/
     * `DynamicTemplatePackRegistry` 用 `listContents()` 扫描时复用，避免
     * 两处各写一份字符串拼接）。
     */
    public static function dirPrefix(string $dir): string
    {
        return self::PREFIX . "/{$dir}";
    }

    public static function topPrefix(): string
    {
        return self::PREFIX;
    }
}
