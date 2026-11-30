<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 带语言前缀页面的站内链接带同一前缀。
 *
 * 当前请求路径首段是已启用、且不是默认语言的语言码时（`/en/...`），把渲染出的 HTML 里指向前缀路由的站内地址
 * （`href`、脚本用的 `data-*-url|href|link`，以及 GET 表单的 `action`）改成 `/{lang}/...`。在 {@see ThemeRenderer} 出 HTML 的那一处统一做，
 * 模板函数（`url_*`、`mac_url_*`）、v10 转换包与模板里写死的路径一并覆盖，不必逐个改。
 *
 * - 只改首段在 {@see SEGMENTS}（与 `ContentLangRedirectMiddleware` 同一份，均有 `:lang/` 路由变体）里的地址；
 *   `user/*`、`lang/switch`、`api/*` 等不动。
 * - `url_rule` 改过的页型：其模板首段所在的地址一律不加前缀，
 *   由调用方经 `$unsafeSegments` 传入。
 * - `<link>`（canonical、hreflang）不动：它们本来就按各自语言给出规范地址。
 * - 默认语言、无前缀的请求不调用本类，输出逐字不变。
 */
final class LangPrefixedLinks
{
    /**
     * 有 `:lang/` 前缀变体的路由首段（`app/web/route/route.php`）。：补 `plot`、`map`、`comment`、`ai-chat`；
     * 与路由表的一致性由 `tests/Unit/Theme/LangSegmentsRouteIssue1312Test.php` 守住，`lang-switch.js` 的同名清单须逐字一致。
     */
    public const SEGMENTS = ['type', 'vod', 'play', 'down', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'label', 'search', 'gbook', 'plot', 'map', 'comment', 'ai-chat'];

    /**
     * 当前请求的非默认语言前缀；默认语言、未启用或无前缀时为 null。
     *
     * @param array<mixed> $enabled 后台 `lang.enabled`
     */
    public static function activeLang(string $path, array $enabled, string $default): ?string
    {
        $first = explode('/', trim($path, '/'), 2)[0];

        return $first !== $default && in_array($first, array_map('strval', $enabled), true) ? $first : null;
    }

    /**
     * `url_rule` 里改过的页型模板首段（这些首段下的地址可能是自定义形状，不能加前缀）。
     *
     * @param array<string, mixed> $current  `url_rule` 当前值
     * @param array<string, mixed> $factory  `url_rule` 出厂值
     *
     * @return list<string>
     */
    public static function unsafeSegments(array $current, array $factory): array
    {
        $out = [];
        foreach ($factory as $type => $default) {
            if (!is_string($default) || !str_starts_with($default, '/')) {
                continue;
            }
            $value = (string) ($current[$type] ?? $default);
            if ($value !== $default) {
                $out[] = self::firstSegment($value);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 给一个站内地址加前缀；不满足条件时原样返回。
     *
     * @param list<string> $unsafeSegments
     */
    public static function path(string $url, string $lang, array $unsafeSegments = []): string
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }
        $segment = self::firstSegment($url);
        if (!in_array($segment, self::SEGMENTS, true) || in_array($segment, $unsafeSegments, true)) {
            return $url;
        }

        return '/' . $lang . $url;
    }

    /**
     * @param list<string> $unsafeSegments
     */
    public static function apply(string $html, string $lang, array $unsafeSegments = []): string
    {
        return (string) preg_replace_callback('/<([a-zA-Z][a-zA-Z0-9-]*)\b[^<>]*>/', static function (array $tag) use ($lang, $unsafeSegments): string {
            $name = strtolower($tag[1]);
            if ($name === 'link') {
                return $tag[0];
            }
            // `data-*-url` / `data-*-href` / `data-*-link`：脚本拿来拼链接的地址模板（如 `data-vod-url-tpl`）。
            $attrs = 'href|data-[a-z0-9-]*(?:url|href|link)[a-z0-9-]*';
            if ($name === 'form' && preg_match('/\smethod\s*=\s*["\']?post/i', $tag[0]) !== 1) {
                $attrs .= '|action';
            }

            return (string) preg_replace_callback(
                '/(\s(?:' . $attrs . ')\s*=\s*)(["\'])(\/[^"\'\s<>]*)\2/i',
                static fn (array $m): string => $m[1] . $m[2] . self::path($m[3], $lang, $unsafeSegments) . $m[2],
                $tag[0],
            );
        }, $html);
    }

    private static function firstSegment(string $path): string
    {
        return (preg_split('#[/?\#.]#', ltrim($path, '/'), 2) ?: [''])[0];
    }
}
