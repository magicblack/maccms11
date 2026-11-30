<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

use app\common\cache\RawRedis;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 三个数据源共用的 GET JSON（v10 `HttpClient::curlPostWithTimeout($url, '', $headers, N, false)`）：走 `SafeHttpClient`（SSRF 防线、跟随重定向、体积上限），
 * 任何失败返回空数组。日志只记数据源标识与异常类名，**不记 URL**（TMDB 的 `api_key` 在查询串里）。
 *
 * **失败记忆**：出站抛异常后，在 Valkey 记一个 {@see self::FAILURE_TTL} 秒的失败标记（key 只含数据源标识），
 * 标记存续期间同一数据源直接返回空数组、不出站。对话主路径同步出站，一个挂掉的源否则会让每个对话请求都吃满 `SafeHttpClient` 的超时（连接 5 秒/总 20 秒）。
 * Valkey 自身读写失败时放行出站（不让这个保护层变成新的故障点），且同一实例内只试一次，避免 Valkey 挂起时每个数据源都多等一次读超时。
 * 只有与关键词无关的失败才记标记，见 {@see self::isSourceWideFailure()}。
 */
final class ExternalSourceHttp
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    /** 失败标记存活秒数。 */
    public const FAILURE_TTL = 60;

    private bool $valkeyDown = false;

    public function __construct(private readonly SafeHttpClient $httpClient, private readonly Cache $cache)
    {
    }

    /**
     * @param list<string> $headers `Name: value` 形式
     *
     * @return array<mixed>
     */
    public function getJson(string $provider, string $url, array $headers): array
    {
        if ($this->isCoolingDown($provider)) {
            return [];
        }

        $map = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(': ', $line, 2) + [1 => ''];
            $map[$name]     = self::stripLineBreaks($value);
        }

        try {
            $body = $this->httpClient->get($url, self::MAX_BYTES, $map)->body;
        } catch (Throwable $e) {
            Log::warning('ai_search.external_failed ' . $provider . ' ' . $e::class);
            if (self::isSourceWideFailure($e)) {
                $this->markFailed($provider);
            }

            return [];
        }
        if ($body === '') {
            return [];
        }
        $json = json_decode($body, true);

        return is_array($json) ? $json : [];
    }

    /** 请求头取值里的 CR/LF 一律去掉，防配置值夹带换行注入额外请求头。 */
    public static function stripLineBreaks(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }

    /** 远端响应里的地址只放行 http/https（`javascript:`、`data:` 等一律丢弃）。 */
    public static function isHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * 出站失败是否与关键词无关（据此记失败标记、让该源短时间内不再出站）。超时、连接失败、5xx 等都算；4xx 里只有 401/403/407/429
     * （密钥失效、被封禁、代理鉴权、限流）算——400/404/422 之类可能只是这一个关键词触发的，记了会让该源对所有关键词都静默。
     */
    public static function isSourceWideFailure(Throwable $e): bool
    {
        if ($e instanceof NetworkException && $e->kind === NetworkErrorKind::ClientError) {
            return in_array($e->statusCode, [401, 403, 407, 429], true);
        }

        return true;
    }

    private function isCoolingDown(string $provider): bool
    {
        if ($this->valkeyDown) {
            return false;
        }
        try {
            $store = $this->cache->store('redis');
            $key   = $store->getCacheKey('ext_fed:fail:' . $provider);

            return (bool) RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->exists($key));
        } catch (Throwable $e) {
            $this->valkeyDown = true;
            Log::warning('ai_search.external_failure_memory_unavailable ' . $e::class);

            return false;
        }
    }

    private function markFailed(string $provider): void
    {
        if ($this->valkeyDown) {
            return;
        }
        try {
            $store = $this->cache->store('redis');
            $key   = $store->getCacheKey('ext_fed:fail:' . $provider);
            RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->set($key, '1', ['EX' => self::FAILURE_TTL]));
        } catch (Throwable $e) {
            $this->valkeyDown = true;
            Log::warning('ai_search.external_failure_memory_unavailable ' . $e::class);
        }
    }
}
