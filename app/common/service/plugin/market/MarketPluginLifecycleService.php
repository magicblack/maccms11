<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginMigrationRunner;
use app\common\plugin\PluginRegistry;
use app\common\plugin\PluginRouteService;
use app\common\service\ConfigService;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

final class MarketPluginLifecycleService
{
    public function __construct(
        private readonly PluginManagementLoader $loader,
        private readonly PluginMigrationRunner $migrationRunner,
        private readonly PluginLifecycleLock $lock,
        private readonly PluginRouteService $routeService,
        private readonly ConfigService $configService,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function row(string $slug): ?array
    {
        return Db::name('plugin')->where('slug', $slug)->where('source', 'market')->find();
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function describe(array $row): array
    {
        return [
            'slug'         => (string) $row['slug'], 'name' => (string) $row['name'], 'version' => (string) $row['version'], 'author' => (string) $row['author'],
            'intro'        => (string) ($row['intro'] ?? ''), 'image' => (string) ($row['image'] ?? ''), 'price' => '0.00', 'legacy_meta' => false,
            'status'       => (int) $row['status'], 'hooks' => json_decode((string) $row['hooks_snapshot'], true) ?? [],
            'installed_at' => $row['installed_at'], 'updated_at' => $row['updated_at'],
            'source'       => 'market', 'market_version' => $row['market_version'], 'signature_verified' => (bool) $row['signature_verified'], 'catalog_item_id' => $row['catalog_item_id'],
        ];
    }

    /** @return array<string, mixed> */
    public function install(string $slug, string $version): array
    {
        if (!PluginPackageKeys::isValidSlug($slug) || !PluginPackageKeys::isValidVersion($version)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        return $this->lock->run($slug, fn (): array => $this->installLocked($slug, $version));
    }

    /** @return array<string, mixed> */
    private function installLocked(string $slug, string $version): array
    {
        $loaded = null;
        try {
            $rows = Db::name('plugin')->select()->toArray();
            $row  = null;
            foreach (array_merge(PluginRegistry::slugs(), array_column($rows, 'slug')) as $candidate) {
                if (str_replace('-', '_', (string) $candidate) === $slug && $candidate !== $slug) {
                    throw new ApiException(ErrorCode::PluginSlugConflict);
                }
            }
            if (PluginRegistry::has($slug)) {
                throw new ApiException(ErrorCode::PluginSlugConflict);
            }
            foreach ($rows as $candidate) {
                if ($candidate['slug'] === $slug) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row !== null) {
                if ($row['source'] !== 'market' || $row['market_version'] !== $version) {
                    throw new ApiException(ErrorCode::PluginSlugConflict);
                }
                if ((int) $row['status'] > 0) {
                    throw new ApiException(ErrorCode::PluginAlreadyInstalled);
                }
            }
            $loaded = $this->loader->load($slug, $version, $row !== null ? (string) $row['package_hash'] : null);
            $plugin = $loaded->plugin;
            // ：路由声明形状不过就不安装（不落状态）；冲突校验放到启用时（依赖当时已启用的插件集合）。
            $this->routeService->assertShape($plugin);
            try {
                $this->migrationRunner->migrateUpFromPath($slug, $loaded->root . '/migrations', (array) ($loaded->manifest['migrations'] ?? []), $loaded->root);
            } catch (Throwable) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }
            [$verified, $catalogId] = $this->provenance($loaded->reader, $slug, $version);
            $now                    = date('Y-m-d H:i:s');
            $routesSnapshot         = json_encode(PluginRouteService::snapshotOf($plugin), JSON_THROW_ON_ERROR);
            $values                 = [
                'slug'               => $slug, 'name' => $plugin->name(), 'version' => $plugin->version(), 'author' => $plugin->author(),
                'intro'              => (string) ($loaded->manifest['intro'] ?? ''), 'image' => (string) ($loaded->manifest['image'] ?? ''),
                'status'             => 1, 'hooks_snapshot' => json_encode($plugin->hooks(), JSON_THROW_ON_ERROR), 'updated_at' => $now,
                'source'             => 'market', 'market_version' => $version, 'package_hash' => $loaded->manifest['package_hash'], 'entry_class' => $loaded->manifest['entry_class'],
                'signature_verified' => $verified ? 1 : 0, 'catalog_item_id' => $catalogId, 'routes_snapshot' => $routesSnapshot,
            ];
            if ($row === null) {
                Db::name('plugin')->insert($values + ['installed_at' => $now]);
            } else {
                Db::name('plugin')->where('id', $row['id'])->update($values);
            }

            return $this->describe($this->row($slug) ?? []);
        } finally {
            $loaded?->close();
        }
    }

    /** @return array<string, mixed> */
    public function enable(string $slug): array
    {
        return $this->lock->run($slug, fn (): array => $this->enableLocked($slug));
    }

    /** @return array<string, mixed> */
    private function enableLocked(string $slug): array
    {
        $row    = $this->installedRow($slug);
        $loaded = $this->loader->load($slug, (string) $row['market_version'], (string) $row['package_hash']);
        try {
            // ：与内置插件同一条 #761 校验路径（形状 + 冲突），不通过不改状态。
            $this->routeService->validate($slug, $loaded->plugin);
            Db::name('plugin')->where('id', $row['id'])->update([
                'status'          => 2,
                'hooks_snapshot'  => json_encode($loaded->plugin->hooks(), JSON_THROW_ON_ERROR),
                'routes_snapshot' => json_encode(PluginRouteService::snapshotOf($loaded->plugin), JSON_THROW_ON_ERROR),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);

            return $this->describe($this->row($slug) ?? []);
        } finally {
            $loaded->close();
        }
    }

    /** @return array<string, mixed> */
    public function disable(string $slug): array
    {
        return $this->lock->run($slug, fn (): array => $this->disableLocked($slug));
    }

    /** @return array<string, mixed> */
    private function disableLocked(string $slug): array
    {
        $row = $this->installedRow($slug);
        if ((int) $row['status'] !== 2) {
            throw new ApiException(ErrorCode::PluginNotEnabled);
        }
        Db::name('plugin')->where('id', $row['id'])->update(['status' => 1, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->describe($this->row($slug) ?? []);
    }

    /** @return array<string, mixed> */
    public function uninstall(string $slug, bool $dropData): array
    {
        return $this->lock->run($slug, fn (): array => $this->uninstallLocked($slug, $dropData));
    }

    /** @return array<string, mixed> */
    private function uninstallLocked(string $slug, bool $dropData): array
    {
        $row = $this->installedRow($slug);
        if ($dropData) {
            $loaded = $this->loader->load($slug, (string) $row['market_version'], (string) $row['package_hash']);
            try {
                try {
                    $this->migrationRunner->migrateDownFromPath($slug, $loaded->root . '/migrations', (array) ($loaded->manifest['migrations'] ?? []), $loaded->root);
                } catch (Throwable) {
                    throw new ApiException(ErrorCode::PluginPackageUnavailable);
                }
            } finally {
                $loaded->close();
            }
        }
        Db::name('plugin')->where('id', $row['id'])->update(['status' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
        if ($dropData) {
            // ：删除数据同时删除 `plugin.<slug>` 配置（含 secret），同内置插件。
            $this->configService->deleteScope('plugin.' . $slug);
            try {
                Filesystem::disk('s3')->deleteDirectory(PluginPackageKeys::dirPrefix($slug) . '/');
            } catch (Throwable $error) {
                Log::warning('Market plugin object cleanup failed: slug=' . $slug . ' ' . $error->getMessage());
            }
        }

        return $this->describe($this->row($slug) ?? []);
    }

    /** @return array<string, mixed> */
    private function installedRow(string $slug): array
    {
        $row = $this->row($slug);
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        if ((int) $row['status'] === 0) {
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }

        return $row;
    }

    /** @return array{bool, string|null} */
    public function provenance(PluginManagementReader $reader, string $slug, string $version): array
    {
        try {
            $value = PluginProvenance::parse($reader->read(PluginPackageKeys::provenanceKey($slug, $version)));
        } catch (Throwable) {
            return [false, null];
        }

        return $value === null ? [false, null] : [$value['signature_verified'], $value['catalog_item_id']];
    }
}
