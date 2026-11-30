<?php

declare(strict_types=1);

namespace app\common\service\rss;

use app\common\service\ArtPublicService;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\PopedomFilterService;
use app\common\service\SiteResolver;
use app\common\service\UrlRuleService;
use app\common\service\VodPublicService;
use app\common\util\CacheKey;
use app\common\util\InstallDir;
use think\exception\HttpException;
use think\facade\Db;
use XMLWriter;

final class RssFeedService
{
    public const VARIANTS = ['index', 'baidu', 'google', 'so', 'sogou', 'bing', 'sm'];

    public function __construct(
        private readonly VodPublicService $vodService,
        private readonly ArtPublicService $artService,
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
        private readonly SiteResolver $siteResolver,
        private readonly UrlRuleService $urlRuleService,
        private readonly PageCacheService $pageCacheService,
        private readonly CacheKey $cacheKey,
        private readonly PopedomFilterService $popedomFilter,
    ) {
    }

    public static function matchesPath(string $path): bool
    {
        return preg_match('~^/?(?:[A-Za-z-]+/)?rss(?:/|$)~D', $path) === 1;
    }

    public function feed(string $variant, ?string $mapDir, ?int $siteId, ?string $requestDomain): string
    {
        $variant = str_ends_with($variant, '.xml') ? substr($variant, 0, -4) : $variant;
        if (!in_array($variant, self::VARIANTS, true)) {
            throw new HttpException(404, 'Not Found');
        }
        if ($mapDir !== null) {
            $siteId = $this->mappedSite($mapDir, $siteId);
        }
        $site = $siteId !== null ? $this->siteResolver->find($siteId) : null;
        if ($siteId !== null && $site === null) {
            throw new HttpException(404, 'Not Found');
        }
        $domain = $this->domainResolver->canonicalDomain($siteId);
        $scheme = $siteId === null ? $this->domainResolver->canonicalScheme() : $this->domainResolver->bestEffortScheme();
        if ($domain === null || $scheme === null) {
            throw new HttpException(404, 'Not Found');
        }
        $base     = $scheme . '://' . $this->domainResolver->authorityFor($domain) . rtrim(InstallDir::current(), '/');
        $lang     = (string) $this->configService->get('lang')['default'];
        $versions = [];
        foreach (['config', 'domain_resolve', 'site_resolve', 'vod', 'art', 'type'] as $cacheDomain) {
            $versions[] = $this->cacheKey->make($cacheDomain, '_', 'rss');
        }
        // ：开启 popedom_filter 时按游客组排除不可见分类；隐藏集合进缓存键（会员组 type_rules 改动不 bump 上面的域）
        $hidden     = $this->popedomFilter->guestHiddenTypeIds();
        $versions[] = 'hidden:' . implode(',', $hidden);
        $key        = $requestDomain !== null ? $this->pageCacheService->buildKey($requestDomain, $lang, 'rss:' . $variant . ':' . ($siteId ?? 0) . ':' . $base . ':' . hash('sha256', implode('|', $versions)), [], [], false) : null;
        $cached     = $key           !== null ? $this->pageCacheService->get($key) : null;
        if (is_string($cached)) {
            return $cached;
        }
        $global = $this->configService->get('site');
        $xml    = $this->render($variant, $base, (string) ($site['name'] ?? $global['name']), (string) ($site['description'] ?? $global['description']), $hidden);
        if ($key !== null) {
            $this->pageCacheService->put($key, $xml, [PageCacheInvalidator::HOME_TAG], false, $this->pageCacheService->ttlFor('home'));
        }

        return $xml;
    }

    private function mappedSite(string $mapDir, ?int $currentSiteId): int
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,190}$/D', $mapDir) !== 1) {
            throw new HttpException(404, 'Not Found');
        }
        $rows = Db::name('site')->where('status', 1)->where('map_dir', $mapDir)->field('id,map_dir')->select()->toArray();
        $ids  = [];
        foreach ($rows as $row) {
            if ((string) $row['map_dir'] === $mapDir) {
                $ids[] = (int) $row['id'];
            }
        }
        if ($currentSiteId !== null && in_array($currentSiteId, $ids, true)) {
            return $currentSiteId;
        }
        if (count($ids) !== 1) {
            throw new HttpException(404, 'Not Found');
        }

        return $ids[0];
    }

    /**
     * @param array<int, int> $hiddenTypeIds
     */
    private function render(string $variant, string $base, string $name, string $description, array $hiddenTypeIds): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement($variant === 'index' ? 'rss' : 'urlset');
        if ($variant === 'index') {
            $writer->writeAttribute('version', '2.0');
            $writer->writeAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
            $writer->startElement('channel');
            $this->element($writer, 'title', $name);
            $this->element($writer, 'language', 'zh-cn');
            $this->element($writer, 'pubDate', date('Y-m-d H:i:s'));
            $this->element($writer, 'generator', 'Rss Powered By ' . (string) parse_url($base, PHP_URL_HOST));
            $this->element($writer, 'description', $description);
            $this->element($writer, 'link', $base);
        } elseif ($variant === 'google') {
            $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
            $writer->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');
            $writer->writeAttribute('xmlns:video', 'http://www.google.com/schemas/sitemap-video/1.1');
        }
        foreach (['vod' => $this->vodService->feed($hiddenTypeIds), 'art' => $this->artService->feed($hiddenTypeIds)] as $kind => $rows) {
            foreach ($rows as $row) {
                $params = [
                    'id'      => (int) $row['id'],
                    'en'      => $this->urlRuleService->resolveAlias($kind, (int) $row['id'], (string) $row['en']),
                    'type_id' => (int) $row['type_id'],
                    'type_en' => $this->urlRuleService->resolveAlias('type', (int) $row['type_id'], (string) $row['type_en']),
                    'year'    => (int) substr((string) $row['updated_at'], 0, 4),
                    'month'   => (int) substr((string) $row['updated_at'], 5, 2),
                    'day'     => (int) substr((string) $row['updated_at'], 8, 2),
                    'page'    => 1, 'sid' => 1, 'nid' => 1,
                ];
                $url = $base . $this->urlRuleService->build($kind, $params);
                $writer->startElement($variant === 'index' ? 'item' : 'url');
                if ($variant === 'index') {
                    $this->element($writer, 'title', (string) $row['name'] . ' ' . (string) $row['remarks']);
                    $this->element($writer, 'link', $url);
                    $this->element($writer, 'guid', $url);
                    $this->element($writer, 'description', strip_tags((string) $row['content']));
                    $this->element($writer, 'pubDate', (string) $row['updated_at']);
                } else {
                    $this->element($writer, 'loc', $url);
                    if ($variant === 'google') {
                        $writer->startElement('image:image');
                        $this->element($writer, 'image:loc', LegacyApiSupport::imageUrl($row['pic']));
                        $writer->endElement();
                        if ($kind === 'vod') {
                            $writer->startElement('video:video');
                            $this->element($writer, 'video:title', (string) $row['name']);
                            $this->element($writer, 'video:content_loc', $base . $this->urlRuleService->build('play', $params));
                            $this->element($writer, 'video:category', (string) $row['type_name']);
                            $this->element($writer, 'video:view_count', (string) $row['hits']);
                            $this->element($writer, 'video:description', strip_tags((string) $row['content']));
                            $writer->endElement();
                        }
                    } else {
                        $this->element($writer, 'lastmod', (string) $row['updated_at']);
                        $this->element($writer, 'changefreq', 'always');
                        $this->element($writer, 'priority', '1.0');
                    }
                }
                $writer->endElement();
            }
        }
        if ($variant === 'index') {
            $writer->endElement();
        }
        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    private function element(XMLWriter $writer, string $name, string $value): void
    {
        $value = mb_scrub($value, 'UTF-8');
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
        $writer->writeElement($name, $value);
    }
}
