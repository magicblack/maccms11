<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginRegistry;
use app\common\service\AppVersionService;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\service\social\SocialRateLimiter;
use app\common\util\Clock;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

final class PluginMarketService
{
    /** 目录最多返回的条数（v10 `Addon::cloudCatalog()` `:345-347`）。 */
    public const CATALOG_MAX_ITEMS = 500;

    /** 照 v10 `UpdateCheckService` 同口径：程序版本不以数字开头（开发环境的 `dev`）时不做兼容判断。 */
    private const COMPARABLE_VERSION = '/\A\d+(?:\.\d+)*(?:[-+._][0-9A-Za-z.+_-]*)?\z/';

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly SignedCatalogFetcher $fetcher,
        private readonly CatalogItemValidator $validator,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly PluginArchiveValidator $archiveValidator,
        private readonly PluginLifecycleLock $lifecycleLock,
        private readonly PluginMarketAuditService $audit,
        private readonly ConfigService $configService,
        private readonly PluginCatalogPublicKeyProvider $publicKeyProvider,
        private readonly Clock $clock,
        private readonly AppVersionService $appVersion,
    ) {
    }

    /**
     * 照 v10 `Addon::cloudCatalog()`（`:336-378`）：已验签目录合并本地安装信息与兼容判断（`enrichItems()`），先截前 500 条再按 `search`
     * 过滤 `slug/name/title/intro`（不区分大小写）。`mock` 开时读仓库内的 mock 目录（不验签、不出站），见 {@see mockItems()}。
     *
     * @return array<string, mixed>
     */
    public function catalog(string $search = ''): array
    {
        $config = $this->configService->get('plugin_market');
        if (($config['enabled'] ?? false) !== true) {
            return ['enabled' => false, 'mock' => false, 'items' => [], 'error' => null];
        }
        $mock = ($config['mock'] ?? false) === true;
        if ($mock) {
            $result = ['items' => $this->mockItems(), 'error' => null];
        } else {
            $result = $this->fetcher->fetch((string) $config['catalog_url'], $this->publicKeyProvider->get((string) ($config['public_key'] ?? '')), (int) $config['cache_ttl'], false, $this->validator->validate(...));
        }
        $items = array_map(static function (mixed $item): array {
            $item = is_array($item) ? $item : [];
            unset($item['package_url'], $item['package_hash'], $item['signature']);

            return $item;
        }, $result['items']);
        $items = array_slice($this->mergeInstalled($items), 0, self::CATALOG_MAX_ITEMS);

        $search = trim($search);
        if ($search !== '') {
            $items = array_values(array_filter($items, static function (array $item) use ($search): bool {
                foreach (['slug', 'name', 'title', 'intro'] as $field) {
                    if (is_string($item[$field] ?? null) && mb_stripos($item[$field], $search) !== false) {
                        return true;
                    }
                }

                return false;
            }));
        }

        return ['enabled' => true, 'mock' => $mock, 'items' => $items, 'error' => $result['error']];
    }

    /**
     * 照 v10 `cloudRefresh()`（`:383-416`）：与安装共用管理员、IP 两个每小时计数（v10 `checkRateLimit()`/`hitRateLimit()` 共用 `addon_market_rl_*`）。
     *
     * @return array<string, mixed>
     */
    public function refreshCatalog(int $adminId, string $ip): array
    {
        $config = $this->configService->get('plugin_market');
        if (($config['enabled'] ?? false) !== true) {
            throw new ApiException(ErrorCode::MarketDisabled);
        }
        if (($config['mock'] ?? false) === true) {
            throw new ApiException(ErrorCode::MarketMockNoInstall);
        }
        try {
            $this->assertRateLimit($adminId, $ip, (int) $config['rate_limit']);
        } catch (ApiException $exception) {
            if ($exception->code() !== ErrorCode::TooManyRequests) {
                throw $exception;
            }
            throw new ApiException(ErrorCode::MarketRateLimited, null, $exception->headers());
        }
        $result = $this->fetcher->fetch((string) $config['catalog_url'], $this->publicKeyProvider->get((string) ($config['public_key'] ?? '')), (int) $config['cache_ttl'], true, $this->validator->validate(...));

        return ['count' => count($result['items']), 'error' => $result['error']];
    }

    /**
     * 照 v10 `AddonCloudService::checkCmsCompat()`（`:440-459`）：`cms_compat.min` / `max` 与当前程序版本 `version_compare`。
     *
     * @param array<string, mixed> $item
     *
     * @return array{ok: bool, msg: string}
     */
    public function cmsCompat(array $item): array
    {
        $compat  = is_array($item['cms_compat'] ?? null) ? $item['cms_compat'] : [];
        $min     = trim(is_scalar($compat['min'] ?? null) ? (string) $compat['min'] : '');
        $max     = trim(is_scalar($compat['max'] ?? null) ? (string) $compat['max'] : '');
        $current = $this->appVersion->version();
        if (preg_match(self::COMPARABLE_VERSION, $current) !== 1) {
            return ['ok' => true, 'msg' => ''];
        }
        if ($min !== '' && version_compare($current, $min, '<')) {
            return ['ok' => false, 'msg' => (string) lang('plugin_market.compat_low', ['min' => $min, 'current' => $current])];
        }
        if ($max !== '' && version_compare($current, $max, '>')) {
            return ['ok' => false, 'msg' => (string) lang('plugin_market.compat_high', ['max' => $max, 'current' => $current])];
        }

        return ['ok' => true, 'msg' => ''];
    }

    /**
     * v10 `addon_cloud.mock`（`AddonCloudService::loadMockItems()` `:478-505`）：仓库内的本地目录骨架，只供界面联调，不验签、不出站、不能安装。
     *
     * @return array<int, array<string, mixed>>
     */
    private function mockItems(): array
    {
        $raw     = @file_get_contents(dirname(__DIR__, 5) . '/resources/market/plugin-catalog.mock.json');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $items   = [];
        foreach (is_array($decoded['items'] ?? null) ? $decoded['items'] : [] as $item) {
            if (is_array($item) && ($item['status'] ?? 'approved')                                                              === 'approved'
                                && is_string($item['id'] ?? null) && preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $item['id']) === 1
                                && is_string($item['slug'] ?? null) && PluginPackageKeys::isValidSlug($item['slug'])) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function assertRateLimit(int $adminId, string $ip, int $limit): void
    {
        $this->rateLimiter->assert('plugin_market', 'admin:' . $adminId, $limit, 3600);
        $this->rateLimiter->assert('plugin_market', 'ip:' . $ip, $limit, 3600);
    }

    /** @return array<string, mixed> */
    public function installConfigured(string $id, int $adminId, string $ip): array
    {
        $config = $this->configService->get('plugin_market');

        return $this->install($id, (string) $config['catalog_url'], $this->publicKeyProvider->get((string) ($config['public_key'] ?? '')), (int) $config['cache_ttl'], $adminId, $ip, (int) $config['rate_limit'], ($config['enabled'] ?? false) === true);
    }

    /** @param array<int, mixed> $items
     * @return array<int, array<string, mixed>>
     */
    public function mergeInstalled(array $items): array
    {
        $merged       = [];
        $catalogSlugs = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = (string) ($item['slug'] ?? '');
            if ($slug !== '') {
                $catalogSlugs[$slug] = true;
            }
            $compat                               = $this->cmsCompat($item);
            $item['compat_ok']                    = $compat['ok'];
            $item['compat_msg']                   = $compat['msg'];
            $item['installed']                    = false;
            $item['local_version']                = null;
            $item['local_market_version']         = null;
            $item['local_cmp']                    = null;
            $item['installed_signature_verified'] = false;
            $merged[]                             = $item;
        }
        foreach (Db::name('plugin')->where('source', 'market')->order('id')->select()->toArray() as $plugin) {
            $slug = (string) ($plugin['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            // `local_version` 照 v10 是插件自己的版本（入口 `version()`，安装时写进 `plugin.version`），可与目录 `version` 比较；
            // 对象存储版本号（`YmdHis`）另放 `local_market_version`，版本切换用。
            $localVersion = (string) ($plugin['version'] ?? '');
            $installed    = [
                'installed'                    => true,
                'local_version'                => $localVersion !== '' ? $localVersion : null,
                'local_market_version'         => $plugin['market_version'] ?? null,
                'installed_signature_verified' => (bool) ($plugin['signature_verified'] ?? false),
            ];
            if (isset($catalogSlugs[$slug])) {
                foreach ($merged as &$item) {
                    if (($item['slug'] ?? null) === $slug) {
                        $item = [...$item, ...$installed];
                        // v10 `compareLocal()`：本地版本与目录版本的大小关系，-1 = 目录更新（可升级）。
                        $item['local_cmp'] = $localVersion !== '' && is_string($item['version'] ?? null) && $item['version'] !== ''
                            ? version_compare($localVersion, $item['version'])
                            : null;
                    }
                }
                unset($item);
            } else {
                $merged[] = ['id' => null, 'slug' => $slug, 'title' => (string) ($plugin['name'] ?? $slug), 'version' => $localVersion, ...$installed,
                    'local_cmp'   => null, 'compat_ok' => true, 'compat_msg' => '', 'in_catalog' => false];
            }
        }

        return $merged;
    }

    /** @return array<string, mixed> */
    public function install(string $id, string $catalogUrl, string $publicKey, int $ttl, int $adminId, string $ip, int $limit, bool $enabled = true): array
    {
        if (!$enabled) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::MarketDisabled->value, '', false);
            throw new ApiException(ErrorCode::MarketDisabled);
        }
        if (($this->configService->get('plugin_market')['mock'] ?? false) === true) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::MarketMockNoInstall->value, '', false);
            throw new ApiException(ErrorCode::MarketMockNoInstall);
        }
        try {
            $this->assertRateLimit($adminId, $ip, $limit);
        } catch (ApiException $exception) {
            if ($exception->code() !== ErrorCode::TooManyRequests) {
                $this->audit->record($adminId, $id, '', '', $exception->code()->value, '', false);
                throw $exception;
            }
            $this->audit->record($adminId, $id, '', '', ErrorCode::MarketRateLimited->value, '', false);
            throw new ApiException(ErrorCode::MarketRateLimited, null, $exception->headers());
        }
        $result = $this->fetcher->fetch($catalogUrl, $publicKey, $ttl, true, $this->validator->validate(...));
        if ($result['error'] !== null && $result['items'] === []) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::MarketCatalogUnavailable->value, '', false);
            throw new ApiException(ErrorCode::MarketCatalogUnavailable);
        }
        $item = null;
        foreach ($result['items'] as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $id && ($candidate['status'] ?? 'approved') !== 'delisted') {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::MarketItemNotFound->value, '', false);
            throw new ApiException(ErrorCode::MarketItemNotFound);
        }
        $slug = (string) $item['slug'];
        // 照 v10 `installById()` `:157-161`：目录项声明的 CMS 版本范围不含当前版本时拒绝，审计 `denied_compat`。
        $compat = $this->cmsCompat($item);
        if (!$compat['ok']) {
            $this->audit->record($adminId, $id, $slug, (string) ($item['version'] ?? ''), 'denied_compat', (string) ($item['package_hash'] ?? ''), true);
            throw new ApiException(ErrorCode::MarketIncompatible, $compat['msg']);
        }
        if (PluginRegistry::has($slug) || Db::name('plugin')->where('slug', $slug)->where('source', 'builtin')->find() !== null) {
            $this->audit->record($adminId, $id, $slug, (string) ($item['version'] ?? ''), ErrorCode::PluginSlugConflict->value, (string) ($item['package_hash'] ?? ''), true);
            throw new ApiException(ErrorCode::PluginSlugConflict);
        }

        try {
            return $this->lifecycleLock->run($slug, fn (): array => $this->installUnlocked($id, $item, $adminId));
        } catch (ApiException $exception) {
            if ($exception->code() === ErrorCode::PluginInstallBusy) {
                $this->audit->record($adminId, $id, $slug, (string) ($item['version'] ?? ''), $exception->code()->value, (string) ($item['package_hash'] ?? ''), true);
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function installUnlocked(string $id, array $item, int $adminId): array
    {
        $slug        = (string) $item['slug'];
        $version     = '';
        $tmp         = null;
        $writtenKeys = [];
        try {
            $response = $this->http->get((string) $item['package_url'], 10 * 1024 * 1024);
            $expected = substr((string) $item['package_hash'], 7);
            if (!hash_equals($expected, hash('sha256', $response->body))) {
                throw new ApiException(ErrorCode::MarketPackageInvalid);
            }
            $version       = $this->availableVersion($slug);
            $temporaryPath = tempnam(sys_get_temp_dir(), 'plugin-market-');
            if ($temporaryPath === false || file_put_contents($temporaryPath, $response->body) === false) {
                throw new ApiException(ErrorCode::MarketPackageInvalid);
            }
            $tmp       = $temporaryPath;
            $validated = $this->archiveValidator->validate($tmp, $slug);
            $manifest  = $validated['manifest'];
            foreach ($validated['files'] as $relpath => $content) {
                $fileKey       = PluginPackageKeys::fileKey($slug, $version, (string) $relpath);
                $writtenKeys[] = $fileKey;
                Filesystem::disk('s3')->write($fileKey, $content);
            }
            @unlink($tmp);
            $manifestKey   = PluginPackageKeys::manifestKey($slug, $version);
            $writtenKeys[] = $manifestKey;
            Filesystem::disk('s3')->write($manifestKey, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $provenanceKey = PluginPackageKeys::provenanceKey($slug, $version);
            $writtenKeys[] = $provenanceKey;
            Filesystem::disk('s3')->write($provenanceKey, json_encode(['signature_verified' => true, 'source' => 'catalog', 'catalog_item_id' => $id, 'admin_id' => $adminId, 'created_at' => date(DATE_ATOM)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $this->audit->record($adminId, $id, $slug, $version, 'success', (string) $item['package_hash'], true);
            return ['slug' => $slug, 'version' => $version, 'package_hash' => $item['package_hash'], 'catalog_item_id' => $id, 'signature_verified' => true];
        } catch (ApiException $exception) {
            foreach ($writtenKeys as $writtenKey) {
                try {
                    Filesystem::disk('s3')->delete($writtenKey);
                } catch (Throwable) {
                }
            }
            $this->audit->record($adminId, $id, $slug, $version, $exception->code()->value, (string) ($item['package_hash'] ?? ''), true);
            throw $exception;
        } catch (Throwable $exception) {
            Log::record('plugin market package rejected slug=' . $slug . ': ' . $exception->getMessage(), 'warning');
            foreach ($writtenKeys as $writtenKey) {
                try {
                    Filesystem::disk('s3')->delete($writtenKey);
                } catch (Throwable) {
                }
            }
            $this->audit->record($adminId, $id, $slug, $version, ErrorCode::MarketPackageInvalid->value, (string) ($item['package_hash'] ?? ''), true);
            throw new ApiException(ErrorCode::MarketPackageInvalid);
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function availableVersion(string $slug): string
    {
        $timestamp = (int) $this->clock->now();
        $storage   = Filesystem::disk('s3');
        for ($attempt = 0; $attempt < 1000; ++$attempt) {
            $version = date('YmdHis', $timestamp + $attempt);
            if ($storage->fileExists(PluginPackageKeys::manifestKey($slug, $version))
                || $storage->fileExists(PluginPackageKeys::provenanceKey($slug, $version))) {
                continue;
            }
            $occupied = false;
            foreach ($storage->listContents(PluginPackageKeys::dirPrefix($slug) . '/files/' . $version, true) as $object) {
                if ($object->isFile()) {
                    $occupied = true;
                    break;
                }
            }
            if (!$occupied) {
                return $version;
            }
        }

        throw new ApiException(ErrorCode::MarketPackageInvalid);
    }
}
