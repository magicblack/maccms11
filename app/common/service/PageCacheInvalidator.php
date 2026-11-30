<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 页面缓存失效（阶段 14「SEO、静态化、多域名」计划任务包 14B，v11 取舍 2）。
 *
 * **失效必须是事件驱动的，不靠 TTL 碰运气；失效逻辑集中在本类，各内容域的
 * Service 只在保存／删除成功后调用本类的对应方法，不各自维护标签规则。**
 * `PageCacheService::ttlFor()` 提供的 TTL 只是兜底上限。
 *
 * ## 标签体系
 *
 * - `content:<domain>:<id>`：单条内容详情页（`<domain>` ∈
 *   vod/art/manga/actor/role/topic/website/live）。
 * - `category:<domain>:<categoryId>`：该内容所属分类的列表页。只有
 *   vod/art/manga/actor/website 五个域有分类概念（`type_id`，`live` 是
 *   `cate_id`，同样走这个标签，`<domain>` 传 `live`）；role/topic 没有分类，
 *   调用方传 `null` 时本类跳过这个标签。
 * - `home`：首页。八个内容域任何一条保存/删除都可能影响首页推荐位，统一
 *   失效，不做"首页到底聚合了哪些域"的精细判断（复杂度/收益不成比例）。
 * - `sitemap:shard:<n>`：sitemap 分片，本包只定义标签名与失效方法，实际
 *   生成/写入由 14C 负责（见 `docs/contracts/theme-seo.md` 本包追加段落）。
 * - `type:<typeId>`：分类页本身（`/type/{en}`，阶段 18U「静态生成」新增）。
 *   分类页展示的是 `type` 表自身的数据（名称/子分类/父分类引用），不是
 *   该分类下的内容列表——与 `category:<domain>:<categoryId>` 是两个不同的
 *   失效目标：后者是"分类下的内容列表页"（本类原有职责，8 个内容域
 *   写入时触发），前者是"分类这一行自己"（`TypeService` 写入时触发）。
 *   两者不能合并成一个标签，否则内容保存会连带失效与它毫无关系的分类
 *   元数据页，反之亦然。
 * - `domain:<domain>`：某个 DNS 域名下**全部**页面缓存（阶段 19「模板/
 *   主题管理」计划任务包 TPL-1 新增）。模板切换/在线编辑保存会改变该
 *   域名下全部页面的渲染结果，与"某条内容变了"这种细粒度标签不同，
 *   需要整域失效。**订正**：设计文档 3.1 节原以为 `CacheKey::
 *   bumpDomain()` 已经嵌入 `PageCacheService` 的 key（`v{版本号}`
 *   分量），核实 `PageCacheService::buildKey()` 源码后发现并非如此——
 *   该类的 key 从未引用 `CacheKey`，`bumpDomain()` 只驱动 `CacheKey::
 *   make()` 这条完全独立的缓存体系（`ConfigService`/`SiteResolver`/
 *   `DomainResolver` 等在用的那一套），两者是不同命名空间下的两套
 *   失效机制。因此改走本类已有的标签体系实现整域失效，而不是新增
 *   `CacheKey::bumpDomain()` 调用——`app\common\util\PageCacheGate::
 *   remember()` 对每一次成功写入都额外打上这个标签（见该类实现），
 *   本类只需要新增 {@see invalidateDomain()} 这一个失效入口。
 *
 * ## 接入点
 *
 * 八个内容域的 `XxxService::save()`（`create()`/`update()` 共用的私有
 * `save()`/`persist()` 流程）与 `delete()`（回收站物理删除）末尾，紧跟着
 * 既有的 `$this->cacheKey->bumpDomain('<domain>')` 调用之后，各加一行本类
 * 调用。批量端点（`batch()`，含 recycle/restore/批量 set/replace）**不在
 * 本次接入范围**——批量场景一次可能触及上千行、类型也可能被批量改写
 * （`set.type_id`），要做到与单条保存同等精度需要额外查询旧值，超出本包
 * "严格按计划范围"的边界；这段时间内 TTL 仍会兜底过期，已在报告里作为
 * 已知限制说明。
 */
final class PageCacheInvalidator
{
    public function __construct(private readonly PageCacheService $pageCacheService)
    {
    }

    public function invalidateContent(string $domain, int $id, ?int $categoryId): void
    {
        $this->pageCacheService->invalidateTag(self::contentTag($domain, $id));

        if ($categoryId !== null) {
            $this->pageCacheService->invalidateTag(self::categoryTag($domain, $categoryId));
        }

        $this->pageCacheService->invalidateTag(self::HOME_TAG);
    }

    /**
     * `delete()` 一次物理删除多行时的便捷封装，逐行调用 {@see invalidateContent()}。
     *
     * @param array<int, array{id: int, category_id: ?int}> $rows
     */
    public function invalidateContentMany(string $domain, array $rows): void
    {
        foreach ($rows as $row) {
            $this->invalidateContent($domain, $row['id'], $row['category_id']);
        }
    }

    /**
     * 预留给 14C：sitemap 某个分片重新生成后调用，使引用旧分片内容的页面
     * 缓存（若有）失效。本包不生成 sitemap，仅提供标签与失效入口。
     */
    public function invalidateSitemapShard(int $shard): void
    {
        $this->pageCacheService->invalidateTag(self::sitemapShardTag($shard));
    }

    public function invalidateHome(): void
    {
        $this->pageCacheService->invalidateTag(self::HOME_TAG);
    }

    /**
     * 某个 DNS 域名下全部页面缓存整域失效（阶段 19 任务包 TPL-1，类文档
     * 「标签体系」`domain:<domain>` 一节）。返回实际删除的 key 数——调用方
     * （`TemplateCacheInvalidationService`）不强制要求非零，域名下当前
     * 没有任何缓存条目时返回 0 也是正常情况，不是失败。
     */
    public function invalidateDomain(string $domain): int
    {
        return $this->pageCacheService->invalidateTag(self::domainTag($domain));
    }

    /**
     * `TypeService::create()`/`update()`/`delete()` 保存成功后调用（阶段
     * 18U 新增，紧跟既有的 `$this->cacheKey->bumpDomain('type')` 调用之后，
     * 同 8 个内容域「接入点」一节的既定写法）。**已知限制**：只失效该分类
     * 自己的页面，不级联失效引用它的子分类页（子分类页展示父分类的
     * `id`/`en`/`name` 引用，父分类改名后子分类页要等 `ttl_category`
     * 兜底过期才会更新）——同批次内容域的批量端点未接入精确失效是同一类
     * 已知限制，级联需要额外查询"谁的父分类是它"，超出本次接入范围。
     */
    public function invalidateType(int $typeId): void
    {
        $this->pageCacheService->invalidateTag(self::typeTag($typeId));
    }

    /**
     * 分类的模板名（`tpl`/`tpl_detail`/…）改动后调用：分类页（`type:<id>`）与该分类下全部内容详情页
     * （`category:<domain>:<id>`，详情页渲染时按分类模板名选模板）一并失效。`$mid` 不在
     * 1/2/8/11/12（vod/art/actor/website/manga）里时只失效分类页。
     */
    public function invalidateTypeTemplates(int $typeId, int $mid): void
    {
        $this->invalidateType($typeId);

        $domain = match ($mid) {
            1       => 'vod',
            2       => 'art',
            8       => 'actor',
            11      => 'website',
            12      => 'manga',
            default => null,
        };
        if ($domain !== null) {
            $this->pageCacheService->invalidateTag(self::categoryTag($domain, $typeId));
        }
    }

    /**
     * `POST /admin/page-cache/purge` 按标签清除：标签是任意字符串（不是枚举），
     * 站长/运维可以直接填 `content:vod:123` 这类具体标签，也可以填
     * `home`/`sitemap:shard:0`。返回实际删除的 key 总数。
     *
     * @param array<int, string> $tags
     */
    public function purgeByTags(array $tags): int
    {
        $count = 0;
        foreach ($tags as $tag) {
            $count += $this->pageCacheService->invalidateTag($tag);
        }

        return $count;
    }

    public function purgeAll(): int
    {
        return $this->pageCacheService->purgeAll();
    }

    public const HOME_TAG = 'home';

    public static function contentTag(string $domain, int $id): string
    {
        return sprintf('content:%s:%d', $domain, $id);
    }

    public static function categoryTag(string $domain, int $categoryId): string
    {
        return sprintf('category:%s:%d', $domain, $categoryId);
    }

    public static function sitemapShardTag(int $shard): string
    {
        return sprintf('sitemap:shard:%d', $shard);
    }

    public static function typeTag(int $typeId): string
    {
        return sprintf('type:%d', $typeId);
    }

    public static function domainTag(string $domain): string
    {
        return sprintf('domain:%s', $domain);
    }
}
