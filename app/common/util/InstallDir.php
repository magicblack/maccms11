<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use Throwable;

/**
 * 子目录部署前缀。
 *
 * 应用内部一律产出从站点根开始的「应用相对路径」（`/vod/1.html`），部署前缀只在出入口处理：
 * 入站由 `app\Request::pathinfo()`/`url()` 去掉（{@see strip()}），出站由 `InstallDirPrefix` 中间件
 * 与少数拼绝对地址的地方加上（{@see prefix()}）。取值规范化为 `/` 或 `/a/`、`/a/b/`。
 */
final class InstallDir
{
    public const ROOT = '/';

    /**
     * 不能作为第一段的名字：v11 自己的顶层路径、应用名、入口文件、静态目录、内容语言前缀。
     * 第一段和它们重名时，「路径是否已带前缀」的判断会把真实路由当成前缀。
     */
    public const RESERVED = [
        'admin', 'api', 'web', 'index.php', 'api.php', 'admin.php', 'static', 'static_new', 'theme', 'storage', 'upload',
        'favicon.ico', 'robots.txt', 'actor', 'ai-chat', 'art', 'down', 'gbook', 'healthz', 'label', 'lang', 'live', 'manga',
        'map', 'play', 'player', 'plot', 'pwa', 'role', 'rss', 'search', 'site-publish', 'topic', 'type', 'user', 'vod',
        'website', 'sitemap.xml', 'zh-hans', 'zh-hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt',
    ];

    private const MAX_LENGTH = 100;

    /** 规范化；不合法返回 null。空串与 `/` 都是根目录。 */
    public static function normalize(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === self::ROOT) {
            return self::ROOT;
        }
        if (strlen($raw) > self::MAX_LENGTH || str_contains($raw, '//')) {
            return null;
        }
        $segments = explode('/', trim($raw, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/\A[A-Za-z0-9._-]+\z/', $segment) !== 1) {
                return null;
            }
        }
        if (in_array(strtolower($segments[0]), self::RESERVED, true)) {
            return null;
        }

        return '/' . implode('/', $segments) . '/';
    }

    /**
     * 路径的第一段有可能是前缀吗：空路径或第一段是保留名时不可能（install_dir 的第一段不允许用保留名），调用方据此跳过读配置，
     * 不给 `/`、`/api/...`、`/admin/...`、`/vod/...` 这类绝大多数请求多加一次 Valkey 往返。
     */
    public static function mightBePrefixed(string $path): bool
    {
        $first = strtolower(explode('/', ltrim(strtok($path, '?#') ?: '', '/'), 2)[0]);

        return $first !== '' && !in_array($first, self::RESERVED, true);
    }

    /** 当前配置的前缀；读不到配置（库不可用等）按根目录处理。 */
    public static function current(): string
    {
        try {
            $value = app(ConfigService::class)->get('site')['install_dir'] ?? self::ROOT;
        } catch (Throwable) {
            return self::ROOT;
        }

        return self::normalize((string) $value) ?? self::ROOT;
    }

    /**
     * 去掉路径开头的前缀（有就去，没有原样返回）。`$path` 带不带开头的 `/` 都可以，返回时保持原来的形态。
     */
    public static function strip(string $path, string $dir): string
    {
        if ($dir === self::ROOT) {
            return $path;
        }
        $leading = str_starts_with($path, '/');
        $bare    = ltrim($path, '/');
        $head    = trim($dir, '/');
        if ($bare === $head) {
            $bare = '';
        } elseif (str_starts_with($bare, $head . '/')) {
            $bare = substr($bare, strlen($head) + 1);
        } elseif (str_starts_with($bare, $head . '?')) {
            $bare = substr($bare, strlen($head));
        } else {
            return $path;
        }

        return $leading ? '/' . $bare : $bare;
    }

    /**
     * 给应用相对路径加前缀：只处理以单个 `/` 开头的路径；`//` 开头（协议相对）、绝对地址、相对路径、已带前缀的原样返回。
     */
    public static function prefix(string $path, string $dir): string
    {
        if ($dir === self::ROOT || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $path;
        }
        $head = rtrim($dir, '/');
        if ($path === $head || str_starts_with($path, $dir) || str_starts_with($path, $head . '?') || str_starts_with($path, $head . '#')) {
            return $path;
        }

        return $dir . ltrim($path, '/');
    }
}
