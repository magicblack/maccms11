<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\PageCacheInvalidator;
use app\common\service\SiteResolver;

/**
 * 模板切换/发布触发的页面缓存整域失效（阶段 19「模板/主题管理」计划
 * 任务包 TPL-1，设计文档第 3.1 节，末尾「验收方决定」第 2 条）。
 *
 * **受影响域名的判定核实结论**（设计文档原文假设"按域名逐个失效不比
 * 全局失效更贵"，本类是这个判断的具体落地）：
 *
 * - 全局默认站点（`site_id=null`）：`app\common\service\DomainResolver::
 *   canonicalDomain(null)`/`mobileDomainForSite(null)` 已经是"默认站点
 *   的主域名/移动端域名"这一权威判定的现成实现（18W-3 已交付），本类
 *   直接复用，不新增第二套域名解析逻辑。
 * - 具体站点（18W 多站能力落地后）：同一对方法传入该站点 `id` 即可，
 *   `app\common\service\SiteResolver::allEnabledIds()`/`find()` 枚举
 *   "除默认站点外还有哪些启用中的站点"，同样是既有能力的复用。
 *
 * **不使用 `CacheKey::bumpDomain()`**（与设计文档原文的一处偏离，理由见
 * `PageCacheInvalidator` 类文档「标签体系」`domain:<domain>` 一节的
 * 「订正」段落）：核实 `PageCacheService`/`CacheKey` 源码后确认两者是
 * 互不相干的两套缓存体系，`bumpDomain()` 从未参与 `PageCacheService`
 * 的 key 计算。本类改为调用 `PageCacheInvalidator::invalidateDomain()`
 * ——同样是"整域失效"的效果，只是走已有的标签体系而非
 * `CacheKey::bumpDomain()`。
 *
 * **`site_resolve` 缓存域未受影响，本类不调用它的失效**：`SiteResolver`
 * 的整表缓存描述的是"域名 → 站点 id"这一层映射关系，与"某个站点当前
 * 用哪个模板包渲染"完全正交——模板切换不改变任何站点的域名归属，因此
 * 不需要触发 `SiteResolver::invalidate()`。`ConfigService::update()`
 * 写入 `template` scope 时已经会无条件 `bumpDomain('config')`（既有
 * 通用行为，本类不重复），`config` 缓存域与页面缓存也是两回事——本类
 * 只负责设计文档点名的"页面缓存"这一项，逐一核实后不需要再新增其它
 * 缓存域的失效调用。
 */
final class TemplateCacheInvalidationService
{
    public function __construct(
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * `PUT /admin/config/template` 写入 `active`/`mobile_active`/
     * `html_dir` 任一字段后调用：这三个字段只影响默认站点（未建 `site`
     * 行时的站点），因此只失效默认站点的域名。
     */
    public function invalidateDefaultSite(): void
    {
        $this->invalidateSite(null);
    }

    public function invalidateAdsDirectory(): void
    {
        $this->invalidateSite(null);
        foreach ($this->siteResolver->allEnabledIds() as $siteId) {
            $site = $this->siteResolver->find($siteId);
            if ($site !== null && $site['ads_dir'] === '') {
                $this->invalidateSite($siteId);
            }
        }
    }

    /**
     * ：`mobile_active`/`mobile_html_dir`/`mobile_ads_dir` 变化后调用。没配自己手机模板的站群站点手机渲染回落到
     * 全局手机模板与全局手机目录（照 v10 `Init::resolveSite()`），它们的页面缓存也要失效；默认站点由 {@see invalidateDefaultSite()} 负责。
     */
    public function invalidateGlobalMobileFallback(): void
    {
        foreach ($this->siteResolver->allEnabledIds() as $siteId) {
            $site = $this->siteResolver->find($siteId);
            if ($site !== null && $site['mob_template_dir'] === '') {
                $this->invalidateSite($siteId);
            }
        }
    }

    /**
     * 某个模板包 `{$dir}` 的文件被在线编辑保存/删除后调用：找出当前
     * 正在引用这个包的站点（可能是默认站点，也可能是若干个具体站点），
     * 逐一失效——同一个包可能同时被默认站点与若干具体站点引用（各自
     * 独立选择了同一个模板名），不是"只失效第一个命中的"。
     */
    public function invalidateForPack(string $dir): void
    {
        $template = $this->configService->get('template');
        if ($template['active'] === $dir || $template['mobile_active'] === $dir) {
            $this->invalidateSite(null);
        }

        foreach ($this->siteResolver->allEnabledIds() as $siteId) {
            $site = $this->siteResolver->find($siteId);
            if ($site === null) {
                continue;
            }
            if ($site['template_dir'] === $dir || $site['mob_template_dir'] === $dir) {
                $this->invalidateSite($siteId);
            }
        }
    }

    public function invalidateSite(?int $siteId): void
    {
        foreach ([$this->domainResolver->canonicalDomain($siteId), $this->domainResolver->mobileDomainForSite($siteId)] as $domain) {
            if ($domain !== null) {
                $this->pageCacheInvalidator->invalidateDomain($domain);
            }
        }
    }
}
