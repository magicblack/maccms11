<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * `robots.txt`（阶段 14「SEO、静态化、多域名」计划任务包 14C，v11 取舍
 * 5：「`robots.txt` 与 sitemap 按域名各自独立，多域名站点共用一份会把
 * 不该收录的域一起放出去」）。
 *
 * 输入恒为 `DomainResolver::resolve()` 的返回值（由
 * `app\api\middleware\DomainResolve` 中间件写入 `$request->
 * domainContext`），本类不读取请求 `Host`、不重新解析域名——与
 * `SeoMetaService` 同一条防线（见该类文档"取舍 3"一节）。伪造 `Host`
 * 头只会落到 `resolve()` 已经处理好的两种结果之一（命中白名单/回落
 * 主域），返回内容里出现的域名恒是这两种可信值之一。
 *
 * **按 `bind_type` 差异化，不是只在 `Sitemap:` 一行做门面上的不同**
 * （取舍 5 的实质是"不该收录的域不放出去"，不是"每个域名文件字节不同
 * 就算数"）：`site`/`type`/`topic`/`mobile` 全部走 `Allow: /`（独立审核
 * 第一轮 P1 返工：移动域也必须可被抓取），各自指向**自己域名对应的**
 * sitemap 索引地址（不同域名的索引路径不同，见 `SitemapObjectKeys`）——
 * `bind_type=mobile` 是唯一例外，它不附带任何 `Sitemap:` 行。
 *
 * **返工记录（独立审核第一轮 P1）**：初版把 `bind_type=mobile` 整体
 * `Disallow: /`，理由是"移动域与主域共用同一套内容，取舍 7 靠
 * canonical/alternate 互标避免重复内容"——但这个理由要求移动域本身
 * **可被抓取**，搜索引擎才谈得上"看到 alternate/canonical 后按重复内容
 * 处理"；整体禁止抓取只会让移动域永远不被索引，`SeoMetaService` 刚做的
 * `alternate` 字段对搜索引擎完全失效。核实 v10 核心 `robots.txt`
 * （单一静态文件 `User-agent: *\nDisallow:`，允许全部抓取，且没有任何
 * 域名差异化）与 Google 的 separate-mobile-urls 方案（明确要求主域/
 * 移动域都可抓取，只是用 `<link rel="alternate">`/`canonical` 互相
 * 标注）后改正：移动域改为 `Allow: /`，**只保留**"不附带独立 Sitemap:
 * 行"这一点——避免 sitemap 索引被重复收录仍然合理，且这一点本身就足以
 * 让移动域 robots 与主域 robots 保持可区分的差异（取舍 5）。
 */
final class RobotsService
{
    /**
     * @param array{domain: ?string, bind_type: string, bind_id: ?int, site_id?: ?int, is_mobile: bool, matched: bool} $domainContext
     */
    public function render(array $domainContext): string
    {
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin/',
            'Disallow: /api/',
        ];

        if ($domainContext['bind_type'] !== 'mobile') {
            $sitemapUrl = $this->sitemapIndexUrl($domainContext['domain']);
            if ($sitemapUrl !== null) {
                $lines[] = '';
                $lines[] = 'Sitemap: ' . $sitemapUrl;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function sitemapIndexUrl(?string $domain): ?string
    {
        if ($domain === null || $domain === '') {
            return null;
        }

        $base = SitemapObjectKeys::publicBaseUrl();
        if ($base === null) {
            return null;
        }

        return $base . '/' . SitemapObjectKeys::indexKey($domain);
    }
}
