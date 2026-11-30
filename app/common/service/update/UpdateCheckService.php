<?php

declare(strict_types=1);

namespace app\common\service\update;

use app\common\service\AppVersionService;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\SafeHttpClient;
use Closure;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 在线升级「检查新版本」。
 * 只做「检查并提示」，**不做**一键在线升级（`Update::step1/2/3`：下载更新包、解压覆盖代码、执行增量 SQL，作者裁定 22，与 rsync
 * 发布模型冲突）。
 *
 * - 检查源 `update.check_url`（出厂空串）；为空返回 `configured=false`，**不发出站请求**。
 * - 出站走 `SafeHttpClient`（协议白名单、私网拦截、体积上限）；**不携带任何版本或环境信息**（v10 会上传版本、PHP 与框架版本，
 *   v11 不上传，隐私收紧，类别 2）。
 * - 上游响应两种 JSON 形状：自定义 `{version, notes, url, published_at}` 与 GitHub Releases `latest`（`tag_name`、`body`、
 *   `html_url`、`published_at`）。版本号去掉一个前导 `v` 后须匹配 `[0-9A-Za-z._+-]{1,64}`，否则视为上游异常。`notes` 当纯文本
 *   （截断 4000 字符、不转义，客户端必须按文本输出），`url` 只接受 http/https。
 * - 比较用 `version_compare()`（v10 用字符串 `>`，`1.9.0` 与 `1.10.0` 会判反）；当前版本是 `dev` 或任一方不以数字开头时
 *   `comparable=false`、`has_update=false`。
 * - 缓存（`Cache::store('redis')`，无状态、多节点共享，键 `update_check:v1`）：成功 6 小时、失败 10 分钟（负缓存，防打爆出站）。
 *   缓存里只放上游解析结果，`has_update` 每次按当前版本现算；缓存条目带检查源 URL 的指纹，改了 `check_url` 立即失效。
 *   Valkey 故障按未命中处理、直接出站一次。
 * - 上游失败一律不抛给调用方（照 v10 静默忽略）：`has_update=false`，`error` 取固定分类码 `unreachable`/`invalid_response`/`blocked`，
 *   并写一条 warning 日志（只含主机与状态码，不含响应正文）。
 */
final class UpdateCheckService
{
    public const ERROR_UNREACHABLE      = 'unreachable';
    public const ERROR_INVALID_RESPONSE = 'invalid_response';
    public const ERROR_BLOCKED          = 'blocked';

    private const CACHE_KEY      = 'update_check:v1';
    private const TTL_SUCCESS    = 21600;
    private const TTL_FAILURE    = 600;
    private const MAX_BODY_BYTES = 262144;
    private const NOTES_MAX      = 4000;
    private const VERSION_FORMAT = '/\A[0-9A-Za-z._+-]{1,64}\z/';
    private const COMPARABLE     = '/\A\d+(?:\.\d+)*(?:[-+._][0-9A-Za-z.+_-]*)?\z/';

    /** @var Closure(string): mixed */
    private readonly Closure $cacheGet;

    /** @var Closure(string, string, int): void */
    private readonly Closure $cachePut;

    /** @var Closure(string): void */
    private readonly Closure $warningLogger;

    /**
     * @param (Closure(string): mixed)|null             $cacheGet
     * @param (Closure(string, string, int): void)|null $cachePut
     * @param (Closure(string): void)|null              $warningLogger
     */
    public function __construct(
        private readonly ConfigService $configService,
        private readonly AppVersionService $versionService,
        private readonly SafeHttpClient $http = new SafeHttpClient(),
        ?Closure $cacheGet = null,
        ?Closure $cachePut = null,
        ?Closure $warningLogger = null,
    ) {
        $this->cacheGet = $cacheGet ?? static fn (string $key): mixed => Cache::store('redis')->get($key);
        $this->cachePut = $cachePut ?? static function (string $key, string $value, int $ttl): void {
            Cache::store('redis')->set($key, $value, $ttl);
        };
        $this->warningLogger = $warningLogger ?? static function (string $message): void {
            Log::record($message, 'warning');
        };
    }

    /**
     * @return array{configured: bool, current_version: string, latest_version: ?string, has_update: bool, comparable: bool, notes: ?string, url: ?string, published_at: ?string, checked_at: ?string, error: ?string}
     */
    public function check(): array
    {
        $current  = $this->versionService->version();
        $checkUrl = trim((string) ($this->configService->get('update')['check_url'] ?? ''));

        if ($checkUrl === '') {
            return [
                'configured'      => false,
                'current_version' => $current,
                'latest_version'  => null,
                'has_update'      => false,
                'comparable'      => false,
                'notes'           => null,
                'url'             => null,
                'published_at'    => null,
                'checked_at'      => null,
                'error'           => null,
            ];
        }

        $entry = $this->lookup($checkUrl) ?? $this->fetchAndStore($checkUrl);

        $latest     = $entry['latest_version'];
        $comparable = $latest !== null && preg_match(self::COMPARABLE, $current) === 1 && preg_match(self::COMPARABLE, $latest) === 1;

        return [
            'configured'      => true,
            'current_version' => $current,
            'latest_version'  => $latest,
            'has_update'      => $comparable && version_compare((string) $latest, $current, '>'),
            'comparable'      => $comparable,
            'notes'           => $entry['notes'],
            'url'             => $entry['url'],
            'published_at'    => $entry['published_at'],
            'checked_at'      => $entry['checked_at'],
            'error'           => $entry['error'],
        ];
    }

    /**
     * @return array{latest_version: ?string, notes: ?string, url: ?string, published_at: ?string, checked_at: string, error: ?string}|null
     */
    private function lookup(string $checkUrl): ?array
    {
        try {
            $raw = ($this->cacheGet)(self::CACHE_KEY);
        } catch (Throwable) {
            return null;
        }
        if (!is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['source'] ?? null) !== self::sourceFingerprint($checkUrl)) {
            return null;
        }

        return [
            'latest_version' => is_string($decoded['latest_version'] ?? null) ? $decoded['latest_version'] : null,
            'notes'          => is_string($decoded['notes'] ?? null) ? $decoded['notes'] : null,
            'url'            => is_string($decoded['url'] ?? null) ? $decoded['url'] : null,
            'published_at'   => is_string($decoded['published_at'] ?? null) ? $decoded['published_at'] : null,
            'checked_at'     => is_string($decoded['checked_at'] ?? null) ? $decoded['checked_at'] : date('c'),
            'error'          => is_string($decoded['error'] ?? null) ? $decoded['error'] : null,
        ];
    }

    /**
     * @return array{latest_version: ?string, notes: ?string, url: ?string, published_at: ?string, checked_at: string, error: ?string}
     */
    private function fetchAndStore(string $checkUrl): array
    {
        $entry = $this->fetch($checkUrl);

        try {
            ($this->cachePut)(
                self::CACHE_KEY,
                (string) json_encode($entry + ['source' => self::sourceFingerprint($checkUrl)], JSON_UNESCAPED_UNICODE),
                $entry['error'] === null ? self::TTL_SUCCESS : self::TTL_FAILURE,
            );
        } catch (Throwable) {
            // Valkey 故障：本次结果照常返回，只是没缓存。
        }

        return $entry;
    }

    /**
     * @return array{latest_version: ?string, notes: ?string, url: ?string, published_at: ?string, checked_at: string, error: ?string}
     */
    private function fetch(string $checkUrl): array
    {
        $checkedAt = date('c');
        $failure   = static fn (string $error): array => [
            'latest_version' => null, 'notes' => null, 'url' => null, 'published_at' => null, 'checked_at' => $checkedAt, 'error' => $error,
        ];
        $host = (string) (parse_url($checkUrl, PHP_URL_HOST) ?: '?');

        try {
            $response = $this->http->get($checkUrl, self::MAX_BODY_BYTES, ['Accept' => 'application/json']);
        } catch (BlockedUrlException) {
            ($this->warningLogger)(sprintf('在线升级检查被出站安全策略拦截 host=%s', $host));

            return $failure(self::ERROR_BLOCKED);
        } catch (Throwable $e) {
            ($this->warningLogger)(sprintf('在线升级检查请求失败 host=%s kind=%s', $host, (new \ReflectionClass($e))->getShortName()));

            return $failure(self::ERROR_UNREACHABLE);
        }

        if ($response->status < 200 || $response->status > 299) {
            ($this->warningLogger)(sprintf('在线升级检查上游返回非 2xx host=%s status=%d', $host, $response->status));

            return $failure(self::ERROR_UNREACHABLE);
        }

        $parsed = self::parse($response->body);
        if ($parsed === null) {
            ($this->warningLogger)(sprintf('在线升级检查上游响应无法解析 host=%s status=%d', $host, $response->status));

            return $failure(self::ERROR_INVALID_RESPONSE);
        }

        return $parsed + ['checked_at' => $checkedAt, 'error' => null];
    }

    /**
     * @return array{latest_version: string, notes: ?string, url: ?string, published_at: ?string}|null
     */
    private static function parse(string $body): ?array
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return null;
        }

        $rawVersion = $json['version'] ?? $json['tag_name'] ?? null;
        if (!is_string($rawVersion)) {
            return null;
        }
        $version = str_starts_with($rawVersion, 'v') ? substr($rawVersion, 1) : $rawVersion;
        if (preg_match(self::VERSION_FORMAT, $version) !== 1) {
            return null;
        }

        $notes = $json['notes']        ?? $json['body'] ?? null;
        $url   = $json['url']          ?? $json['html_url'] ?? null;
        $at    = $json['published_at'] ?? null;

        return [
            'latest_version' => $version,
            'notes'          => is_string($notes) ? mb_substr($notes, 0, self::NOTES_MAX) : null,
            'url'            => is_string($url) && preg_match('#\Ahttps?://\S+\z#i', $url) === 1 ? $url : null,
            'published_at'   => is_string($at)  && strlen($at) <= 64 ? $at : null,
        ];
    }

    private static function sourceFingerprint(string $checkUrl): string
    {
        return hash('sha256', $checkUrl);
    }
}
