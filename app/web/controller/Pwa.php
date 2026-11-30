<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\pwa\PwaService;
use think\App;
use think\Response;

/**
 * PWA 三件套：`GET /pwa/manifest.json`、`GET /pwa/sw.js`、
 * `GET /pwa/offline`。内容在 {@see PwaService}，本类只做转发与响应头。
 *
 * 三个地址与语言前缀无关（不提供 `/{lang}/pwa/...` 变体），不走 `PageCacheGate`（内容不随登录态与内容更新而变，浏览器缓存足够）。
 * 维护模式（`MaintenanceMode`，v10 `check_site_status()` 覆写为空）与 PC/WAP 切换对这三条路径的行为见该中间件类文档。
 */
final class Pwa extends BaseController
{
    public function __construct(App $app, private readonly PwaService $pwaService)
    {
        parent::__construct($app);
    }

    public function manifest(): Response
    {
        /** @var array{site_id?: int|null}|null $context */
        $context = $this->request->domainContext;
        $body    = (string) json_encode($this->pwaService->manifest($context['site_id'] ?? null, $this->request->installDir()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->cached($body, 'application/manifest+json; charset=utf-8', ['Cache-Control' => 'public, max-age=3600']);
    }

    public function sw(): Response
    {
        $sw = $this->pwaService->serviceWorker($this->request->installDir());

        return $this->cached($sw['content'], 'application/javascript; charset=utf-8', [
            'Cache-Control'          => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Service-Worker-Allowed' => '/',
        ], $sw['etag']);
    }

    public function offline(): Response
    {
        $requested = $this->request->get('lang');
        $lang      = $this->pwaService->resolveLang(is_string($requested) ? $requested : null);

        $this->app->lang->switchLangSet($lang);
        $texts = [
            'title'  => lang('pwa.offline_title'),
            'desc'   => lang('pwa.offline_desc'),
            'home'   => lang('pwa.offline_home'),
            'reload' => lang('pwa.offline_reload'),
        ];

        return $this->cached($this->pwaService->offlineHtml($lang, $texts), 'text/html; charset=utf-8', ['Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * @param array<string, string> $headers
     */
    private function cached(string $body, string $contentType, array $headers, ?string $etag = null): Response
    {
        $etag ??= '"' . sha1($body) . '"';
        $headers += ['Content-Type' => $contentType, 'ETag' => $etag];

        /** @var string|null $ifNoneMatch */
        $ifNoneMatch = $this->request->header('if-none-match');
        if ($ifNoneMatch !== null && self::ifNoneMatchHits($ifNoneMatch, $etag)) {
            return response('', 304)->header($headers);
        }

        return response($body, 200)->header($headers);
    }

    /**
     * `If-None-Match` 弱比较（RFC 9110 §8.8.3.2，同 `Player::ifNoneMatchHits()`）。
     */
    private static function ifNoneMatchHits(string $header, string $etag): bool
    {
        $header = trim($header);
        if ($header === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
