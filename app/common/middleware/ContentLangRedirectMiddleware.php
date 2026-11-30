<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\ConfigService;
use app\common\util\DeviceCategoryClassifier;
use app\common\util\LangPrefixedLinks;
use app\common\util\LangResolver;
use Closure;
use think\Request;
use think\Response;

final class ContentLangRedirectMiddleware
{
    /** ：与站内链接加前缀共用一份。 */
    private const PREFIXES = LangPrefixedLinks::SEGMENTS;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly LangResolver $langResolver,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $path = '/' . ltrim($request->pathinfo(), '/');
        if ($this->excluded($path)) {
            return $next($request);
        }

        $config  = $this->configService->get('lang');
        $enabled = array_values(array_filter((array) ($config['enabled'] ?? []), 'is_string'));
        $default = (string) ($config['default'] ?? 'zh-Hans');
        if (count($enabled) <= 1 || $this->hasLanguagePrefix($path, $enabled)) {
            return $next($request);
        }

        $uaHeader = $request->header('User-Agent');
        $ua       = is_string($uaHeader) ? $uaHeader : '';
        if (DeviceCategoryClassifier::classify($ua) === DeviceCategoryClassifier::BOT) {
            return $next($request);
        }

        $cookie   = $request->cookie('content_lang');
        $selected = is_string($cookie) ? $cookie : '';
        if (!in_array($selected, $enabled, true)) {
            $langParam = $request->get('lang');
            $selected  = is_string($langParam) ? $langParam : '';
        }
        if (!in_array($selected, $enabled, true)) {
            $acceptHeader = $request->header('Accept-Language');
            $accept       = is_string($acceptHeader) ? $acceptHeader : '';
            $selected     = $this->langResolver->pickFromAcceptLanguage($accept, $enabled) ?? $default;
        }
        if ($selected === $default) {
            return $next($request);
        }

        $queryValue = $request->get();
        $query      = is_array($queryValue) ? $queryValue : [];
        unset($query['lang']);
        $location = '/' . $selected . $path;
        if ($query !== []) {
            $location .= '?' . http_build_query($query);
        }
        $response = redirect($location, 302)->header(['Cache-Control' => 'no-store']);

        return $response->cookie('content_lang', $selected, [
            'expire'   => 30 * 86400,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $request->isSsl(),
        ]);
    }

    private function excluded(string $path): bool
    {
        if ($path === '/' || $path === '/healthz' || str_starts_with($path, '/user/') || str_starts_with($path, '/site-publish/') || str_starts_with($path, '/player/')) {
            return true;
        }
        $segments = explode('/', trim($path, '/'));
        $segment  = $segments[0];
        return !in_array(strtolower($segment), self::PREFIXES, true);
    }

    /** @param array<int, string> $enabled */
    private function hasLanguagePrefix(string $path, array $enabled): bool
    {
        $segments = explode('/', trim($path, '/'));
        $segment  = $segments[0];
        return in_array($segment, $enabled, true);
    }
}
