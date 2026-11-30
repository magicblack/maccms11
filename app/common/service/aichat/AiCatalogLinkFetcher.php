<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\cache\RawRedis;
use app\common\service\aichat\external\ExternalSourceHttp;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use Closure;
use think\Cache;
use think\facade\Lang;
use think\facade\Log;
use Throwable;

/**
 * AI 对话的目录链接：漫画（AniList GraphQL）与图书（Google Books）。
 *
 * - 关键词（原问题）为空 -> 空。每个来源最多 `catalog_per_source`（1..8）条，链接去重按小写 URL。
 * - AniList（`anilist_enabled`）：POST `https://graphql.anilist.co`，查 `Page(page:1, perPage:N){media(search, type: MANGA, sort: SEARCH_MATCH){id siteUrl title{...}}}`；
 *   响应带 `errors` 即空；`siteUrl` 非空且是合法 URL 才收；标题取 `native > english > romaji > userPreferred` 第一个非空，全空用「漫画 #<id>」，
 *   链接标题套「%s（AniList）」。
 * - Google Books（`google_books_enabled` 且 `google_books_api_key` 非空）：GET `https://www.googleapis.com/books/v1/volumes?q=&maxResults=&key=`（RFC3986 编码）；
 *   取 `volumeInfo.title` 与 `volumeInfo.infoLink`（缺则 `selfLink`），任一为空丢弃，链接标题套「%s（Google Books）」。
 * - 条目形状 `{title, url, source:'external', provider:'anilist'|'google_books'}`。任何失败（网络、非 JSON、非 2xx）返回空，不抛异常。
 *
 * **与 v10 的差异**：(类别 2) 链接必须是 http/https（v10 只过 `FILTER_VALIDATE_URL`，`javascript://` 之类也算合法），日志不记 URL（Google 的 `key` 在查询串里）；
 * (类别 1) 出站走 `SafeHttpClient`（AniList 用配置的 `timeout`，Google 用客户端默认超时）；链接标题文案取自 v10 语言包、九种语言。
 *
 * **缓存与失败短路**：对话是公开端点，叠在站外目录联合之上最坏串行外呼约 92 秒，匿名对话还会消耗 Google Books 配额。
 * 所以每个来源的结果按（来源、小写关键词、条数、界面语言）哈希缓存 {@see self::CACHE_TTL} 秒，出站失败（抛异常、非 JSON、AniList 带 `errors`）记 {@see self::FAILURE_TTL} 秒失败标记，期间该来源不出站。
 * Valkey key 只含来源标识与哈希，不含 api key。缓存的是已套好界面语言标题的链接，所以界面语言进哈希。Valkey 读写失败时放行出站，同一实例只试探一次（避免 Valkey 挂起时每个来源都多等一次读超时）。
 * 缓存命中优先于失败标记；缓存值任何一行形状不对整条当未命中。可能由关键词触发的 4xx（{@see ExternalSourceHttp::isSourceWideFailure()}）既不记标记也不写缓存。
 */
final class AiCatalogLinkFetcher
{
    private const MAX_BYTES = 1024 * 1024;

    /** 成功结果（含「确实没有结果」）的缓存秒数。 */
    public const CACHE_TTL = 600;

    /** 出站失败标记存活秒数。 */
    public const FAILURE_TTL = 60;

    private bool $valkeyDown = false;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $httpClient,
        private readonly Cache $cache,
    ) {
    }

    /**
     * @return list<array{title: string, url: string, source: string, provider: string}>
     */
    public function fetchAll(string $keyword): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }
        $cfg     = $this->configService->get('ai_search');
        $timeout = max(3, (int) $cfg['timeout']);
        $per     = max(1, min(8, (int) $cfg['catalog_per_source']));

        $out = [];
        if ((bool) $cfg['anilist_enabled']) {
            $out = array_merge($out, $this->through('anilist', $keyword, $per, fn (): array|false|null => $this->anilist($keyword, $per, $timeout)));
        }
        if ((bool) $cfg['google_books_enabled']) {
            $key = trim((string) $cfg['google_books_api_key']);
            if ($key !== '') {
                $out = array_merge($out, $this->through('google_books', $keyword, $per, fn (): array|false|null => $this->googleBooks($keyword, $key, $per)));
            }
        }

        return $this->dedupeByUrl($out);
    }

    /**
     * 缓存命中直接返回；失败标记存续返回空；否则出站，`null`（失败）记标记、`false`（只与本次关键词有关的失败）什么都不记、其余结果写缓存。
     *
     * @param Closure(): (list<array{title: string, url: string, source: string, provider: string}>|null|false) $fetch
     *
     * @return list<array{title: string, url: string, source: string, provider: string}>
     */
    private function through(string $provider, string $keyword, int $limit, Closure $fetch): array
    {
        $cacheKey = 'ai_chat:catalog:' . $provider . ':' . sha1(mb_strtolower($keyword, 'UTF-8') . '|' . $limit . '|' . Lang::getLangSet());
        $failKey  = 'ai_chat:catalog_fail:' . $provider;

        [$cached, $cooling] = $this->lookup($cacheKey, $failKey);
        if ($cached !== null) {
            return $cached;
        }
        if ($cooling) {
            return [];
        }

        $links = $fetch();
        if ($links === false) {
            return [];
        }
        if ($links === null) {
            $this->remember($failKey, '1', self::FAILURE_TTL);

            return [];
        }
        $this->remember($cacheKey, (string) json_encode($links, JSON_UNESCAPED_UNICODE), self::CACHE_TTL);

        return $links;
    }

    /**
     * @return array{0: list<array{title: string, url: string, source: string, provider: string}>|null, 1: bool} [缓存命中的链接或 null, 失败标记是否存续]
     */
    private function lookup(string $cacheKey, string $failKey): array
    {
        if ($this->valkeyDown) {
            return [null, false];
        }
        try {
            $store = $this->cache->store('redis');
            $keys  = [$store->getCacheKey($cacheKey), $store->getCacheKey($failKey)];
            /** @var array{0: string|false, 1: string|false} $values */
            $values = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->mget($keys));
        } catch (Throwable $e) {
            $this->valkeyDown = true;
            Log::warning('ai_search.catalog_cache_unavailable ' . $e::class);

            return [null, false];
        }
        $rows = is_string($values[0]) ? json_decode($values[0], true) : null;

        return [is_array($rows) ? self::cachedLinks($rows) : null, $values[1] !== false];
    }

    /**
     * 缓存值逐行校验形状，任何一行不对返回 `null`（当未命中）。
     *
     * @param array<mixed> $rows
     *
     * @return list<array{title: string, url: string, source: string, provider: string}>|null
     */
    private static function cachedLinks(array $rows): ?array
    {
        $links = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['title'] ?? null) || !is_string($row['url'] ?? null) || !is_string($row['source'] ?? null) || !is_string($row['provider'] ?? null)) {
                return null;
            }
            $links[] = ['title' => $row['title'], 'url' => $row['url'], 'source' => $row['source'], 'provider' => $row['provider']];
        }

        return $links;
    }

    private function remember(string $key, string $value, int $ttl): void
    {
        if ($this->valkeyDown) {
            return;
        }
        try {
            $store = $this->cache->store('redis');
            $name  = $store->getCacheKey($key);
            RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->set($name, $value, ['EX' => $ttl]));
        } catch (Throwable $e) {
            $this->valkeyDown = true;
            Log::warning('ai_search.catalog_cache_unavailable ' . $e::class);
        }
    }

    /**
     * @return list<array{title: string, url: string, source: string, provider: string}>|null|false `null` = 出站失败（不缓存、记失败标记），`false` = 只与本次关键词有关的失败（不缓存、不记标记）
     */
    private function anilist(string $keyword, int $limit, int $timeout): array|false|null
    {
        $query = 'query ($search: String, $perPage: Int) {
  Page(page: 1, perPage: $perPage) {
    media(search: $search, type: MANGA, sort: SEARCH_MATCH) {
      id
      siteUrl
      title { romaji english native userPreferred }
    }
  }
}';
        $body = (string) json_encode(['query' => $query, 'variables' => ['search' => $keyword, 'perPage' => $limit]], JSON_UNESCAPED_UNICODE);

        try {
            $response = $this->httpClient->post(
                'https://graphql.anilist.co',
                $body,
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                self::MAX_BYTES,
                min(5.0, (float) $timeout),
                (float) $timeout,
            );
        } catch (Throwable $e) {
            Log::warning('ai_search.catalog_failed anilist ' . $e::class);

            return ExternalSourceHttp::isSourceWideFailure($e) ? null : false;
        }
        $json = json_decode($response->body, true);
        if (!is_array($json) || !empty($json['errors'])) {
            return null;
        }
        $media = !empty($json['data']['Page']['media']) && is_array($json['data']['Page']['media']) ? $json['data']['Page']['media'] : [];

        $links = [];
        foreach ($media as $m) {
            if (!is_array($m)) {
                continue;
            }
            $url = trim((string) ($m['siteUrl'] ?? ''));
            if (!ExternalSourceHttp::isHttpUrl($url)) {
                continue;
            }
            $title = $this->anilistTitle($m);
            if ($title === '') {
                $title = (string) lang('ai_chat.catalog_manga_fallback', [(string) (int) ($m['id'] ?? 0)]);
            }
            $links[] = ['title' => (string) lang('ai_chat.catalog_link_anilist', [$title]), 'url' => $url, 'source' => 'external', 'provider' => 'anilist'];
            if (count($links) >= $limit) {
                break;
            }
        }

        return $links;
    }

    /**
     * @param array<mixed> $m
     */
    private function anilistTitle(array $m): string
    {
        $t = isset($m['title']) && is_array($m['title']) ? $m['title'] : [];
        foreach (['native', 'english', 'romaji', 'userPreferred'] as $key) {
            if (!empty($t[$key]) && trim((string) $t[$key]) !== '') {
                return trim((string) $t[$key]);
            }
        }

        return '';
    }

    /**
     * @return list<array{title: string, url: string, source: string, provider: string}>|null|false `null` = 出站失败，`false` = 只与本次关键词有关的失败
     */
    private function googleBooks(string $keyword, string $apiKey, int $limit): array|false|null
    {
        $url = 'https://www.googleapis.com/books/v1/volumes?' . http_build_query(['q' => $keyword, 'maxResults' => $limit, 'key' => $apiKey], '', '&', PHP_QUERY_RFC3986);

        try {
            $body = $this->httpClient->get($url, self::MAX_BYTES, ['Accept' => 'application/json'])->body;
        } catch (Throwable $e) {
            Log::warning('ai_search.catalog_failed google_books ' . $e::class);

            return ExternalSourceHttp::isSourceWideFailure($e) ? null : false;
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return null;
        }
        if (empty($json['items']) || !is_array($json['items'])) {
            return [];
        }

        $links = [];
        foreach ($json['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $info  = isset($item['volumeInfo']) && is_array($item['volumeInfo']) ? $item['volumeInfo'] : [];
            $title = trim((string) ($info['title'] ?? ''));
            $link  = '';
            if (!empty($info['infoLink'])) {
                $link = trim((string) $info['infoLink']);
            } elseif (!empty($item['selfLink'])) {
                $link = trim((string) $item['selfLink']);
            }
            if ($title === '' || !ExternalSourceHttp::isHttpUrl($link)) {
                continue;
            }
            $links[] = ['title' => (string) lang('ai_chat.catalog_link_google_books', [$title]), 'url' => $link, 'source' => 'external', 'provider' => 'google_books'];
            if (count($links) >= $limit) {
                break;
            }
        }

        return $links;
    }

    /**
     * @param list<array{title: string, url: string, source: string, provider: string}> $rows
     *
     * @return list<array{title: string, url: string, source: string, provider: string}>
     */
    private function dedupeByUrl(array $rows): array
    {
        $seen = [];
        $out  = [];
        foreach ($rows as $row) {
            $key = strtolower(trim($row['url']));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = 1;
            $out[]      = $row;
        }

        return $out;
    }
}
