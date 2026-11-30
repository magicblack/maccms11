<?php

declare(strict_types=1);

namespace app\common\service\rss;

use app\common\service\ActorPublicService;
use app\common\service\ArtPublicService;
use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\RolePublicService;
use app\common\service\TopicPublicService;
use app\common\service\UrlRuleService;
use app\common\service\VodPublicService;
use app\common\service\WebsitePublicService;

/**
 * 单条内容 RSS（，v10 `index/controller/{Vod,Art,Actor,Role,Topic,Website,Plot}.php::rss()`；`plot` 见 ）：
 * v10 先 `label_<module>_detail()` 取单条，再 `label_fetch('<module>/rss')` 用主题模板渲染。
 *
 * 取数复用各模块前台详情页的同一个读取方法，所以「不存在 / 未审核 / 回收站 / 当前语言不可见」与详情页口径一致，
 * 一律返回 `null`（调用方 404）。`manga` 不在 {@see MODULES} 里：v10 `Manga.php` 没有 `rss()`。
 *
 * `plot`（v10 `Plot::rss()`）取影片详情，模板键名同剧情页 `Plot::show()`：条目放在 `vod`；`link` 是固定的剧情页 `/plot/{id}`。
 *
 * 模板数据：该模块的条目（键名同详情页：`vod`/`art`/…），外加 `rss` 一组现成的频道字段，照 v10 出厂
 * `website/rss.html` 的 `channel`：`title`、`link`（站点绝对地址 + 现行 `url_rule` 下的详情地址）、`description`
 * （v10 `<module>_content|mac_filter_html|mac_substring=200`：简介优先、无简介用正文，`strip_tags` 后截 200 字）、
 * `language`、`generator`（站点地址）、`webmaster`（`site.email`）。文本去掉 XML 1.0 不允许的控制字符；
 * `<`、`&`、`]]>` 由模板的自动转义处理（不用 CDATA：正文里的 `]]>` 会让 CDATA 提前结束，产出非法 XML）。
 */
final class ContentRssService
{
    public const MODULES = ['vod', 'art', 'actor', 'role', 'topic', 'website', 'plot'];

    private const DESCRIPTION_LENGTH = 200;

    public function __construct(
        private readonly VodPublicService $vodService,
        private readonly ArtPublicService $artService,
        private readonly ActorPublicService $actorService,
        private readonly RolePublicService $roleService,
        private readonly TopicPublicService $topicService,
        private readonly WebsitePublicService $websiteService,
        private readonly UrlRuleService $urlRuleService,
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
    ) {
    }

    /**
     * @param string $identity `ClientIdentity::resolve()` 的结果（影片、文章详情要按会员组呈现）
     *
     * @return array<string, mixed>|null 模板数据；`null` = 404
     */
    public function page(string $module, int $id, string $lang, string $identity, ?int $siteId): ?array
    {
        $item = $this->item($module, $id, $lang, $identity);
        if ($item === null) {
            return null;
        }

        $path = $module === 'plot' ? '/plot/' . $id : $this->urlRuleService->buildFromResolved($module, ['id' => $id]);
        if ($path === null) {
            return null;
        }

        $base    = $this->baseUrl($siteId);
        $itemKey = $module === 'plot' ? 'vod' : $module;
        $site    = $this->configService->get('site');

        $blurb       = trim(strip_tags((string) ($item['blurb'] ?? '')));
        $description = $blurb !== '' ? $blurb : trim(strip_tags((string) ($item['content'] ?? '')));

        return [
            $itemKey => $item,
            'rss'    => [
                'title'       => self::xmlText((string) ($item['name'] ?? '')),
                'link'        => self::xmlText($base . $path),
                'description' => self::xmlText(mb_substr($description, 0, self::DESCRIPTION_LENGTH)),
                'language'    => $lang,
                'generator'   => self::xmlText($base),
                'webmaster'   => self::xmlText((string) ($site['email'] ?? '')),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function item(string $module, int $id, string $lang, string $identity): ?array
    {
        $item = match ($module) {
            'vod', 'plot' => $this->vodService->webVodPage($id, $lang, $identity)['vod'] ?? null,
            'art'         => $this->artService->webArtPage($id, $lang, $identity)['art'] ?? null,
            'actor'       => $this->actorService->webDetail($id, $lang),
            'role'        => $this->roleService->webDetail($id, $lang),
            'topic'       => $this->topicService->webDetail($id, $lang, 1, 1)['topic'] ?? null,
            'website'     => $this->websiteService->webDetail($id, $lang),
            default       => null,
        };

        return is_array($item) ? $item : null;
    }

    /**
     * 与全站 `/rss`（{@see RssFeedService::feed()}）同一取法；域名不可确定时返回空串，`link` 只给路径。
     */
    private function baseUrl(?int $siteId): string
    {
        $domain = $this->domainResolver->canonicalDomain($siteId);
        $scheme = $siteId === null ? $this->domainResolver->canonicalScheme() : $this->domainResolver->bestEffortScheme();

        return $domain === null || $scheme === null ? '' : $scheme . '://' . $this->domainResolver->authorityFor($domain);
    }

    private static function xmlText(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }
}
