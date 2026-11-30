<?php

declare(strict_types=1);

namespace app\common\service\seo;

use think\facade\Config;

/**
 * sitemap 产物在对象存储里的 key 命名约定（阶段 14「SEO、静态化、多域名」
 * 计划任务包 14C，取舍 1：产物一律落对象存储，不落节点本地磁盘）。
 * `SitemapBuildService`（生成/清单）与 `RobotsService`（`robots.txt` 里
 * 引用的 `Sitemap:` 地址）共用同一份命名规则，避免两处各写一份、后续
 * 改目录结构要同时改两个地方却漏一个。
 *
 * `$domain` 必须是 `DomainResolver` 产出的规范化值（`DomainNormalizer`
 * 已限制为 `[a-z0-9.-]` 字符集），可以直接安全地拼进对象 key 路径段，
 * 不存在路径穿越或分隔符注入的问题。
 */
final class SitemapObjectKeys
{
    private function __construct()
    {
    }

    public static function indexKey(string $domain): string
    {
        return "sitemaps/{$domain}/sitemap-index.xml";
    }

    public static function shardKey(string $domain, int $shardNumber): string
    {
        return "sitemaps/{$domain}/sitemap-{$shardNumber}.xml";
    }

    public static function manifestKey(string $domain): string
    {
        return "sitemaps/{$domain}/manifest.json";
    }

    /**
     * 对象存储默认盘（`s3`）的公开读取base URL，`RobotsService`/
     * `SitemapBuildService` 共用（同 `DiskImageCleaner::
     * ownDiskPublicUrlPrefix()` 既定的配置读取方式）。未配置时返回
     * `null`，调用方据此降级（不生成 `Sitemap:` 行/索引里的绝对地址）。
     */
    public static function publicBaseUrl(): ?string
    {
        $disk = (string) Config::get('filesystem.default');
        $base = rtrim((string) Config::get('filesystem.disks.' . $disk . '.url'), '/');

        return $base !== '' ? $base : null;
    }
}
