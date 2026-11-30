<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\cache\RawRedis;
use app\common\service\http\SafeHttpClient;
use app\common\util\CacheKey;
use Closure;
use JsonException;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

final class SignedCatalogFetcher
{
    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly CatalogSignatureVerifier $verifier,
        private readonly CacheKey $cacheKey,
        private readonly CatalogItemValidator $validator,
    ) {
    }

    /**
     * `$cacheDomain`：缓存域，只认 `plugin_market`（默认）与 `template_market`，其它值按 `plugin_market` 处理。两边的目录与备份互不影响。
     *
     * @return array{items: array<int, mixed>, error: string|null, cached: bool}
     */
    public function fetch(string $url, string $publicKey, int $ttl = 10800, bool $refresh = false, ?Closure $validate = null, string $cacheDomain = 'plugin_market'): array
    {
        // 两个域各写一处字面量 make()：CacheShapeDomainRegistryScanTest 要求缓存域是字面量（不进动态行白名单）。
        $digest = hash('sha256', $url . "\n" . $publicKey);
        $base   = $cacheDomain === 'template_market'
            ? $this->cacheKey->make('template_market', '_', $digest)
            : $this->cacheKey->make('plugin_market', '_', $digest);
        $error = 'fetch';
        $cache = null;
        try {
            $cache  = Cache::store('redis');
            $cached = !$refresh ? $cache->get($base . ':catalog') : null;
            if (is_array($cached) && is_string($cached['raw'] ?? null)) {
                $cachedCatalog = json_decode($cached['raw'], true, 512, JSON_THROW_ON_ERROR);
                if (is_array($cachedCatalog) && $this->verifier->verify($cachedCatalog, $publicKey) && ($validate === null || $validate($cachedCatalog))) {
                    return ['items' => $this->validator->approvedItems($cachedCatalog), 'error' => null, 'cached' => true];
                }
            }
        } catch (JsonException) {
        } catch (Throwable) {
            $cache = null;
        }

        try {
            $response = $this->http->get($url, 1024 * 1024);
            $error    = 'format';
            $decoded  = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \RuntimeException();
            }
            $error = 'signature';
            if (!$this->verifier->verify($decoded, $publicKey)) {
                throw new \RuntimeException();
            }
            $error = 'format';
            if ($validate !== null && !$validate($decoded)) {
                throw new \RuntimeException();
            }
            $result = ['items' => $this->validator->approvedItems($decoded), 'raw' => $response->body];
            try {
                if ($cache !== null) {
                    $bodyHash = hash('sha256', $response->body);
                    $oldHash  = $cache->get($base . ':body_hash');
                    if ($oldHash === $bodyHash && $cache->has($base . ':catalog') && $cache->has($base . ':backup')) {
                        RawRedis::run($cache, static function (\Redis $handler) use ($cache, $base, $ttl): void {
                            $handler->expire($cache->getCacheKey($base . ':catalog'), $ttl);
                            $handler->expire($cache->getCacheKey($base . ':backup'), $ttl * 10);
                            $handler->expire($cache->getCacheKey($base . ':body_hash'), $ttl * 3);
                        });
                    } else {
                        $cache->set($base . ':catalog', $result, $ttl);
                        $cache->set($base . ':backup', $result, $ttl * 10);
                        $cache->set($base . ':body_hash', $bodyHash, $ttl * 3);
                    }
                }
            } catch (Throwable $exception) {
                Log::record('plugin market cache write failed: ' . $exception->getMessage(), 'warning');
            }

            return ['items' => $result['items'], 'error' => null, 'cached' => false];
        } catch (Throwable $exception) {
            $backup = null;
            try {
                $backup = $cache?->get($base . ':backup');
            } catch (Throwable) {
                $backup = null;
            }
            $backupCatalog = is_array($backup) && is_string($backup['raw'] ?? null) ? json_decode($backup['raw'], true) : null;
            if (is_array($backupCatalog) && $this->verifier->verify($backupCatalog, $publicKey)
                                         && ($validate === null || $validate($backupCatalog))) {
                return ['items' => $this->validator->approvedItems($backupCatalog), 'error' => $error, 'cached' => true];
            }

            return ['items' => [], 'error' => $error, 'cached' => false];
        }
    }
}
