<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\plugin\PluginMigrationRunner;
use app\common\plugin\PluginRouteService;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 市场插件的历史版本列表与版本切换（回滚 / 升级到任一保留的版本，，PLG-5）。
 *
 * 版本不可变、`plugin.market_version` 是版本指针：切换 = 预热目标版本 → 校验 → 更新指针行。**只切代码，不回滚数据库表结构**
 * （设计文档 3.7 节）：回滚不跑任何迁移；升级（目标版本号更大）才用目标版本的 `migrations/` 跑 `migrateUp`，已应用的版本号记在
 * `plugin_<slug>_migrations` 里，重复执行天然幂等。要撤销表结构须走 `POST /admin/plugins/{slug}/uninstall` 带 `drop_data=true` 后重装。
 *
 * 切换后原为启用（2）的插件回到已安装（1）、须站长重新启用——照 v10 升级后置停用（`AddonCloudService.php:315-318`）。
 * 目标版本未签名（出处记录缺失或不合规）时，除 `plugin_market.install` 外还要求超级管理员：切到未签名版本等于让未签名代码在全部节点执行，
 * 与 `POST /admin/plugin-market/upload` 的门槛一致。
 *
 * 每次切换（成功或被拒）写一条历史事件，见 {@see PluginHistoryRecorder}。
 */
final class MarketPluginVersionService
{
    public function __construct(
        private readonly MarketPluginLifecycleService $lifecycle,
        private readonly PluginManagementLoader $loader,
        private readonly PluginMigrationRunner $migrationRunner,
        private readonly PluginLifecycleLock $lock,
        private readonly PluginPackageCache $cache,
        private readonly PluginHistoryRecorder $history,
        private readonly PluginVersionPruner $pruner,
        private readonly UnsignedPluginUploadService $uploadPolicy,
    ) {
    }

    /**
     * @return array{slug: string, current_version: string, versions: list<array<string, mixed>>, events: list<array<string, mixed>>}
     *
     * @throws ApiException not_found（slug 不是市场插件：不存在或内置）
     */
    public function versions(string $slug): array
    {
        if (!PluginPackageKeys::isValidSlug($slug)) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $row = $this->lifecycle->row($slug);
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $current = (string) $row['market_version'];

        $items = [];
        foreach ($this->storedVersions($slug) as $version) {
            $item = $this->describeVersion($slug, $version, $current);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return ['slug' => $slug, 'current_version' => $current, 'versions' => $items, 'events' => $this->history->recent($slug, 50)];
    }

    /**
     * @return array{slug: string, from_version: string, to_version: string, direction: string, status: int}
     *
     * @throws ApiException
     */
    public function switch(string $slug, string $version, ?Admin $admin): array
    {
        if (!PluginPackageKeys::isValidSlug($slug) || !PluginPackageKeys::isValidVersion($version)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $row = $this->lifecycle->row($slug);
        if ($row === null || (int) $row['status'] < 1) {
            // 没有版本指针可切；也不往一个根本不是已登记市场插件的 slug 下写事件对象。
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }

        $from    = (string) $row['market_version'];
        $adminId = $admin === null ? 0 : (int) $admin->id;
        $stage   = ['executing' => false, 'direction' => null];

        try {
            $this->assertTargetExists($slug, $version);
            $this->assertMayActivate($slug, $version, $admin);

            /** @var array{slug: string, from_version: string, to_version: string, direction: string, status: int} $result */
            $result = $this->lock->run($slug, function () use ($slug, $version, &$stage): array {
                return $this->switchLocked($slug, $version, $stage);
            });
        } catch (ApiException $e) {
            $this->recordFailure($slug, $from, $version, $adminId, $e, $stage);
            throw $e;
        }

        $this->history->record($slug, ['action' => $result['direction'], 'from_version' => $result['from_version'], 'to_version' => $version, 'admin_id' => $adminId, 'result' => 'ok', 'reason' => null]);

        try {
            $this->pruner->pruneSlug($slug);
        } catch (Throwable $e) {
            Log::warning('版本切换后的对象存储回收失败（不影响切换结果）：slug=' . $slug . '，' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param array{executing: bool, direction: string|null} $stage
     *
     * @return array{slug: string, from_version: string, to_version: string, direction: string, status: int}
     */
    private function switchLocked(string $slug, string $version, array &$stage): array
    {
        // 锁内重读：等锁期间另一个切换可能已经把指针挪走了。
        $row = $this->lifecycle->row($slug);
        if ($row === null || (int) $row['status'] < 1) {
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }
        $from = (string) $row['market_version'];
        if ($version === $from) {
            throw new ApiException(ErrorCode::PluginVersionAlreadyCurrent);
        }

        $direction = (int) $version > (int) $from ? 'upgrade' : 'rollback';
        $stage     = ['executing' => true, 'direction' => $direction];

        // 同步预热 + manifest 一致性（入口类实例化、钩子白名单）。任何一步失败都还没改 `plugin` 行。
        $loaded = $this->loader->load($slug, $version);
        try {
            $plugin = $loaded->plugin;
            if ($direction === 'upgrade') {
                try {
                    $this->migrationRunner->migrateUpFromPath($slug, $loaded->root . '/migrations', (array) ($loaded->manifest['migrations'] ?? []), $loaded->root);
                } catch (Throwable) {
                    throw new ApiException(ErrorCode::PluginPackageUnavailable);
                }
            }

            // 签名状态与 catalog_item_id 从目标版本的出处记录重读，不沿用旧值（缺失按未签名）。
            [$verified, $catalogId] = $this->lifecycle->provenance($loaded->reader, $slug, $version);
            $status                 = (int) $row['status'] === 2 ? 1 : (int) $row['status'];

            Db::name('plugin')->where('id', $row['id'])->update([
                'market_version'     => $version, 'package_hash' => $loaded->manifest['package_hash'], 'entry_class' => $loaded->manifest['entry_class'],
                'version'            => $plugin->version(), 'name' => $plugin->name(), 'author' => $plugin->author(),
                'hooks_snapshot'     => json_encode($plugin->hooks(), JSON_THROW_ON_ERROR),
                'routes_snapshot'    => json_encode(PluginRouteService::snapshotOf($plugin), JSON_THROW_ON_ERROR),
                'signature_verified' => $verified ? 1 : 0, 'catalog_item_id' => $catalogId,
                'status'             => $status, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } finally {
            $loaded->close();
        }

        return ['slug' => $slug, 'from_version' => $from, 'to_version' => $version, 'direction' => $direction, 'status' => $status];
    }

    /** 目标版本是否存在只看对象存储的 manifest——本地缓存被裁掉的旧版本仍可回滚。 */
    private function assertTargetExists(string $slug, string $version): void
    {
        try {
            $exists = Filesystem::disk('s3')->fileExists(PluginPackageKeys::manifestKey($slug, $version));
        } catch (Throwable) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        if (!$exists) {
            throw new ApiException(ErrorCode::PluginVersionNotFound);
        }
    }

    /**
     * 目标版本未签名（出处记录缺失或不合规）时要求能上传未签名包的身份——和 `POST /admin/plugin-market/upload` 同一个口径
     * 。
     */
    private function assertMayActivate(string $slug, string $version, ?Admin $admin): void
    {
        $provenance = $this->readProvenance($slug, $version);
        if ($provenance !== null && $provenance['signature_verified']) {
            return;
        }
        if (!$this->uploadPolicy->mayActivateUnsigned($admin)) {
            throw new ApiException(ErrorCode::Forbidden);
        }
    }

    /** @return array{signature_verified: bool, source: string, catalog_item_id: string|null}|null */
    private function readProvenance(string $slug, string $version): ?array
    {
        try {
            return PluginProvenance::parse((string) Filesystem::disk('s3')->read(PluginPackageKeys::provenanceKey($slug, $version)));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array{executing: bool, direction: string|null} $stage */
    private function recordFailure(string $slug, string $from, string $version, int $adminId, ApiException $e, array $stage): void
    {
        $this->history->record($slug, [
            'action'       => $stage['executing'] ? (string) $stage['direction'] : 'switch_rejected',
            'from_version' => $from, 'to_version' => $version, 'admin_id' => $adminId, 'result' => 'failed', 'reason' => $e->code()->value,
        ]);
    }

    /** @return list<string> 对象存储里有 manifest 的版本，降序 */
    private function storedVersions(string $slug): array
    {
        $versions = [];
        try {
            foreach (Filesystem::disk('s3')->listContents(PluginPackageKeys::dirPrefix($slug) . '/manifest/', false) as $item) {
                $name = basename((string) $item->path());
                if ($item->isFile() && str_ends_with($name, '.json') && PluginPackageKeys::isValidVersion(substr($name, 0, -5))) {
                    $versions[] = substr($name, 0, -5);
                }
            }
        } catch (Throwable) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        rsort($versions);

        return $versions;
    }

    /** @return array<string, mixed>|null manifest 读不出来的版本不列 */
    private function describeVersion(string $slug, string $version, string $current): ?array
    {
        try {
            $manifest = json_decode((string) Filesystem::disk('s3')->read(PluginPackageKeys::manifestKey($slug, $version)), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($manifest)) {
            return null;
        }

        $provenance = $this->readProvenance($slug, $version);
        $time       = \DateTimeImmutable::createFromFormat('YmdHis', $version);

        return [
            'version'            => $version,
            'created_at'         => $time === false ? null : $time->format('Y-m-d H:i:s'),
            'name'               => (string) ($manifest['name'] ?? ''),
            'manifest_version'   => (string) ($manifest['version'] ?? ''),
            'author'             => (string) ($manifest['author'] ?? ''),
            'package_hash'       => (string) ($manifest['package_hash'] ?? ''),
            'hooks'              => array_values(array_filter((array) ($manifest['hooks'] ?? []), 'is_string')),
            'migrations_count'   => count((array) ($manifest['migrations'] ?? [])),
            'signature_verified' => $provenance !== null && $provenance['signature_verified'],
            'source'             => $provenance['source'] ?? 'unknown',
            'is_current'         => $version === $current,
            'cached_locally'     => $this->cache->isCached($slug, $version),
        ];
    }
}
