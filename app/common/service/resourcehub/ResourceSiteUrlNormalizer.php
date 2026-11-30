<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

/**
 * 「URL 归一化后的 hash」（阶段 18N-A 计划 §2.2）：`resource_site_check`
 * 表按归一化 URL 的 sha256 做唯一键，同一站点写成 `HTTP://Foo.com:80/a/`
 * 与 `http://foo.com/a` 落到同一行，不会因为大小写/默认端口/尾部斜杠这类
 * 无意义差异产生多条检测记录。
 *
 * 归一化规则（只做无损的规范化，不改变 URL 语义）：
 * - scheme/host 转小写；
 * - 去掉与 scheme 相同的默认端口（80/http，443/https）；
 * - 路径为空时补 `/`；非根路径去掉末尾多余的 `/`；
 * - query/fragment 原样保留（不同 query 就是不同资源，不能合并）。
 *
 * 解析失败（不是合法 URL）时原样返回 trim 后的输入交给上层的格式校验
 * 拒绝，本类不负责校验合法性。
 */
final class ResourceSiteUrlNormalizer
{
    public static function normalize(string $url): string
    {
        $url   = trim($url);
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $scheme = strtolower($parts['scheme']);
        $host   = strtolower($parts['host']);

        $port = $parts['port'] ?? null;
        if ($port !== null) {
            $isDefaultHttp  = $scheme === 'http'  && $port === 80;
            $isDefaultHttps = $scheme === 'https' && $port === 443;
            $port           = ($isDefaultHttp || $isDefaultHttps) ? null : $port;
        }

        $path = $parts['path'] ?? '';
        if ($path === '') {
            $path = '/';
        } elseif ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $normalized = $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path;
        if (isset($parts['query']) && $parts['query'] !== '') {
            $normalized .= '?' . $parts['query'];
        }
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $normalized .= '#' . $parts['fragment'];
        }

        return $normalized;
    }

    public static function hash(string $url): string
    {
        return hash('sha256', self::normalize($url));
    }
}
