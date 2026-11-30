<?php

declare(strict_types=1);

namespace app\common\service\template\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\service\plugin\market\SignedCatalogFetcher;
use app\common\service\template\TemplatePackageFileGuard;
use app\common\service\template\TemplatePackageService;
use app\common\service\template\ThemeGate;
use app\common\service\TemplateListService;
use app\common\service\util\SafeZipExtractor;
use think\facade\Log;
use Throwable;

/**
 * 模板市场：签名目录、安装。启用见 `TemplateActivationService`。
 *
 * 目录：复用 #21 的 `SignedCatalogFetcher`（RS256 验签、本体 / 哈希 / 备份三个缓存键与 v10 同 TTL 倍数、失败回落已验签备份），
 * 缓存域 `template_market`，公钥取 {@see TemplateCatalogPublicKeyProvider}（与插件市场互不通用），格式校验 {@see TemplateCatalogItemValidator}。
 * 目录响应剥离 `package_url`、`package_hash`、`signature`。v10 模板市场没有安装限流，这里也不加。
 *
 * 安装顺序（v10 `installPackage()` `:118-223`，任何一步失败都写审计并抛错，该 `dir` 下不留新对象）：开关 → 强制重拉验签目录 → 按 `id` 找项 →
 * `dir` 与内建包同名 409 → 下载（https、公网、10 MiB）→ `hash_equals` 核对 sha256 → 解压到系统临时目录（成败都清理）→ 文件白名单
 * （`TemplatePackageFileGuard`）+ 整包闸门（`ThemeGate::runPackage()`）→ `TemplatePackageService::installMarketVersion()`（不写 `current.json`）。
 */
final class TemplateMarketService
{
    /** v10 没有下载体积上限，这是 v11 新增的安全上限（偏离类别 2）。 */
    public const MAX_PACKAGE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly SignedCatalogFetcher $fetcher,
        private readonly TemplateCatalogItemValidator $validator,
        private readonly TemplateCatalogPublicKeyProvider $publicKeyProvider,
        private readonly ConfigService $configService,
        private readonly TemplateListService $templateListService,
        private readonly TemplatePackageService $packageService,
        private readonly ThemeGate $themeGate,
        private readonly SafeZipExtractor $zipExtractor,
        private readonly TemplateMarketAuditService $audit,
    ) {
    }

    /**
     * `local` 照 v10 `TemplateMarket::index()` 的 `local_templates`：开关关闭时也返回，不依赖出站请求。
     *
     * @return array{enabled: bool, items: array<int, array<string, mixed>>, error: string|null, local: list<array{dir: string, name: string, version: string|null, active: bool}>}
     */
    public function catalog(): array
    {
        $config = $this->configService->get('template_market');
        $local  = $this->localTemplates();
        if (($config['enabled'] ?? false) !== true) {
            return ['enabled' => false, 'items' => [], 'error' => null, 'local' => $local];
        }
        $result = $this->fetch($config, false);

        return ['enabled' => true, 'items' => $this->mergeInstalled($result['items']), 'error' => $result['error'], 'local' => $local];
    }

    /** @return list<array{dir: string, name: string, version: string|null, active: bool}> */
    private function localTemplates(): array
    {
        $active = (string) ($this->configService->get('template')['active'] ?? '');

        return array_map(
            static fn (array $item): array => [...$item, 'active' => $item['dir'] === $active],
            $this->packageService->localTemplates(),
        );
    }

    /** @return array{count: int, error: string|null} */
    public function refreshCatalog(): array
    {
        $config = $this->configService->get('template_market');
        if (($config['enabled'] ?? false) !== true) {
            throw new ApiException(ErrorCode::TemplateMarketDisabled);
        }
        $result = $this->fetch($config, true);
        if ($result['items'] === []) {
            throw new ApiException(ErrorCode::TemplateCatalogUnavailable);
        }

        return ['count' => count($result['items']), 'error' => $result['error']];
    }

    /** @return array{dir: string, version: string, catalog_item_id: string} */
    public function install(string $id, int $adminId): array
    {
        $config = $this->configService->get('template_market');
        if (($config['enabled'] ?? false) !== true) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::TemplateMarketDisabled->value, '');
            throw new ApiException(ErrorCode::TemplateMarketDisabled);
        }

        // v10 `admin/TemplateMarket::install()` 同样强制重拉（`fetchCatalog(true)`），失败时回落已验签备份。
        $result = $this->fetch($config, true);
        if ($result['items'] === []) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::TemplateCatalogUnavailable->value, '');
            throw new ApiException(ErrorCode::TemplateCatalogUnavailable);
        }
        $item = null;
        foreach ($result['items'] as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $id) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            $this->audit->record($adminId, $id, '', '', ErrorCode::TemplateMarketItemNotFound->value, '');
            throw new ApiException(ErrorCode::TemplateMarketItemNotFound);
        }

        $dir  = trim((string) $item['dir']);
        $hash = strtolower(trim((string) $item['package_hash']));
        if (in_array($dir, $this->templateListService->builtinList(), true)) {
            $this->audit->record($adminId, $id, $dir, '', ErrorCode::TemplateDirConflict->value, $hash);
            throw new ApiException(ErrorCode::TemplateDirConflict);
        }

        try {
            $files   = $this->downloadAndVerify($item, $dir, $hash);
            $version = $this->packageService->installMarketVersion($dir, $files, [
                'catalog_item_id' => $id,
                'name'            => (string) $item['name'],
                'catalog_version' => is_scalar($item['version'] ?? null) ? (string) $item['version'] : '',
                'admin_id'        => $adminId,
                'installed_at'    => time(),
            ]);
        } catch (ApiException $e) {
            $this->audit->record($adminId, $id, $dir, '', $e->code()->value, $hash);
            throw $e;
        } catch (Throwable $e) {
            Log::warning('模板市场安装写入失败：id=' . $id . '，dir=' . $dir . '，' . $e->getMessage());
            $this->audit->record($adminId, $id, $dir, '', ErrorCode::TemplatePackageInvalid->value, $hash);
            throw new ApiException(ErrorCode::TemplatePackageInvalid);
        }

        $this->audit->record($adminId, $id, $dir, $version, 'success', $hash);

        return ['dir' => $dir, 'version' => $version, 'catalog_item_id' => $id];
    }

    /**
     * 下载、核对哈希、解压、文件白名单、整包闸门；任一失败抛 `template_package_invalid`（细节只进日志）。
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, string> relpath => 内容
     */
    private function downloadAndVerify(array $item, string $dir, string $hash): array
    {
        try {
            $body = $this->http->get((string) $item['package_url'], self::MAX_PACKAGE_BYTES)->body;
        } catch (Throwable $e) {
            $this->reject($dir, 'download: ' . $e->getMessage());
        }
        if (!hash_equals(substr($hash, 7), hash('sha256', $body))) {
            $this->reject($dir, 'hash_mismatch');
        }

        $files   = [];
        $archive = tempnam(sys_get_temp_dir(), 'template-market-');
        if ($archive === false || file_put_contents($archive, $body) === false) {
            $this->reject($dir, 'temp_write_failed');
        }
        $cleanup = null;
        try {
            $extracted = $this->zipExtractor->extract($archive, sys_get_temp_dir()); // 解压根是其下随机目录，finally 里整个删掉，不留常驻子目录
            $cleanup   = $extracted['cleanup'];
            foreach ($extracted['files'] as $relpath) {
                $content = file_get_contents($extracted['root'] . DIRECTORY_SEPARATOR . $relpath);
                if ($content === false) {
                    throw new \RuntimeException('无法读取解压文件 ' . $relpath);
                }
                $files[$relpath] = $content;
            }
        } catch (Throwable $e) {
            $this->reject($dir, 'unzip: ' . $e->getMessage());
        } finally {
            @unlink($archive);
            if ($cleanup !== null) {
                $this->zipExtractor->remove($cleanup);
            }
        }

        $files  = TemplatePackageFileGuard::unwrap($files);
        $reason = TemplatePackageFileGuard::rejectPackage($files);
        if ($reason !== null) {
            $this->reject($dir, 'file_guard: ' . $reason);
        }
        $gate = $this->themeGate->runPackage($files, $dir);
        if (!$gate->passed) {
            $this->reject($dir, 'theme_gate: ' . implode(' | ', $gate->errors));
        }

        return $files;
    }

    private function reject(string $dir, string $detail): never
    {
        Log::warning('模板市场安装拒绝：dir=' . $dir . '，' . $detail);

        throw new ApiException(ErrorCode::TemplatePackageInvalid);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{items: array<int, mixed>, error: string|null, cached: bool}
     */
    private function fetch(array $config, bool $refresh): array
    {
        return $this->fetcher->fetch(
            (string) $config['catalog_url'],
            $this->publicKeyProvider->get(),
            max(60, (int) $config['cache_ttl']),
            $refresh,
            $this->validator->validate(...),
            'template_market',
        );
    }

    /**
     * 目录项剥离敏感字段、`tags` 字符串按逗号拆成数组（v10 `TemplateMarket::index()` `:43-48`），合并 `installed`、`local_version`、`active`；
     * 对象存储里装过但目录里已没有的包追加在末尾（`in_catalog=false`）。
     *
     * @param array<int, mixed> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function mergeInstalled(array $items): array
    {
        try {
            $installs = $this->packageService->listMarketInstalls();
        } catch (Throwable $e) {
            Log::warning('模板市场读取已安装列表失败：' . $e->getMessage());
            $installs = [];
        }
        $active = (string) ($this->configService->get('template')['active'] ?? '');

        $merged = [];
        $seen   = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            unset($item['package_url'], $item['package_hash'], $item['signature']);
            $tags = $item['tags'] ?? [];
            if (is_string($tags)) {
                $tags = array_values(array_filter(array_map('trim', explode(',', $tags)), static fn (string $t): bool => $t !== ''));
            } elseif (!is_array($tags)) {
                $tags = [];
            }
            $dir                   = trim((string) ($item['dir'] ?? ''));
            $seen[$dir]            = true;
            $item['tags']          = $tags;
            $item['installed']     = isset($installs[$dir]);
            $item['local_version'] = isset($installs[$dir]) ? $installs[$dir]['catalog_version'] : null;
            $item['active']        = $dir !== '' && $dir === $active;
            $merged[]              = $item;
        }
        foreach ($installs as $dir => $install) {
            if (isset($seen[$dir])) {
                continue;
            }
            $merged[] = [
                'id'            => null,
                'name'          => $install['name'],
                'dir'           => $dir,
                'version'       => $install['catalog_version'],
                'tags'          => [],
                'installed'     => true,
                'local_version' => $install['catalog_version'],
                'active'        => $dir === $active,
                'in_catalog'    => false,
            ];
        }

        return $merged;
    }
}
