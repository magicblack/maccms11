<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 详情页的 Open Graph / Twitter Card / schema.org JSON-LD，照 v10 `template/default/html/widget/seos.html`
 * 的 `$__og_tw()`、`$__dump_ld()` 与按页型的分支：影片详情/播放/下载 `video.other` + `VideoObject`，文章 `article` + `Article`，
 * 专题 `article` + `CollectionPage`，演员 `profile` + `Person`。空值不输出（没有封面就不输出 `og:image`/`twitter:image`）。
 *
 * 绝对地址的站点前缀取自 `site.url`（协议 + 主机 + 非默认端口， 口径）加安装目录，不读请求 Host；
 * `site.url` 未配置时 `og:url`、`og:image`、JSON-LD 里的地址字段都不输出（v10 拿不到域名时输出相对地址，社交平台不认相对地址）。
 */
final class SocialMeta
{
    /** 页型 => [og:type, JSON-LD @type] */
    private const KINDS = [
        'vod'   => ['video.other', 'VideoObject'],
        'art'   => ['article', 'Article'],
        'topic' => ['article', 'CollectionPage'],
        'actor' => ['profile', 'Person'],
    ];

    private function __construct()
    {
    }

    /** `https://a.test:8443/cms/` → `https://a.test:8443`（只取协议、主机、非默认端口）；不是 http(s) 绝对地址时返回空串。 */
    public static function siteBase(string $siteUrl): string
    {
        $parts  = parse_url(trim($siteUrl));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }
        $port = $parts['port'] ?? null;
        if (is_int($port) && $port !== ($scheme === 'https' ? 443 : 80)) {
            $host .= ':' . $port;
        }

        return $scheme . '://' . $host;
    }

    /** 站内路径补成绝对地址；已是 http(s) 绝对地址原样返回，`//` 开头补站点协议，站点前缀为空时返回空串。 */
    public static function absolute(string $url, string $base): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        if ($base === '') {
            return '';
        }
        if (str_starts_with($url, '//')) {
            return (str_starts_with($base, 'https://') ? 'https:' : 'http:') . $url;
        }

        return $base . (str_starts_with($url, '/') ? '' : '/') . $url;
    }

    /** v10 `mac_substring(mac_filter_html(...), 150)`：去标签、压空白后截 150 字。 */
    public static function plain(string $text, int $length = 150): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_substr($text, 0, $length, 'UTF-8');
    }

    /**
     * @param string $kind  vod / art / topic / actor，其它值不输出
     * @param string $url   页面绝对地址（空串则不输出 og:url 与 JSON-LD 的地址）
     * @param string $image 封面绝对地址（空串则不输出图片）
     */
    public static function render(string $kind, string $title, string $description, string $url, string $image): string
    {
        $title = self::plain($title, 255);
        if ($title === '' || !isset(self::KINDS[$kind])) {
            return '';
        }
        $description = self::plain($description);
        if ($description === '') {
            $description = $title;
        }
        [$ogType, $ldType] = self::KINDS[$kind];

        $out = self::property('og:type', $ogType)
            . self::property('og:title', $title)
            . self::property('og:description', $description)
            . self::property('og:url', $url)
            . self::property('og:image', $image)
            . self::name('twitter:card', 'summary_large_image')
            . self::name('twitter:title', $title)
            . self::name('twitter:description', $description)
            . self::name('twitter:image', $image);

        $ld = ['@context' => 'https://schema.org', '@type' => $ldType];
        if ($kind === 'art') {
            $ld['headline']    = $title;
            $ld['description'] = $description;
            if ($image !== '') {
                $ld['image'] = [$image];
            }
            if ($url !== '') {
                $ld['mainEntityOfPage'] = ['@type' => 'WebPage', '@id' => $url];
            }
        } else {
            $ld['name']        = $title;
            $ld['description'] = $description;
            if ($image !== '') {
                $ld[$kind === 'vod' ? 'thumbnailUrl' : 'image'] = $image;
            }
            if ($url !== '') {
                $ld['url'] = $url;
            }
        }
        // JSON_HEX_TAG：片名里的 `</script>` 编码成 `\u003C/script\u003E`，不能提前闭合脚本块（同 v10 `$__dump_ld()`）
        $json = json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
        if ($json !== false) {
            $out .= '<script type="application/ld+json">' . $json . "</script>\n";
        }

        return $out;
    }

    private static function property(string $prop, string $content): string
    {
        return $content === '' ? '' : '<meta property="' . $prop . '" content="' . self::h($content) . "\">\n";
    }

    private static function name(string $name, string $content): string
    {
        return $content === '' ? '' : '<meta name="' . $name . '" content="' . self::h($content) . "\">\n";
    }

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
