<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\plugin\PluginRouteService;
use InvalidArgumentException;
use think\facade\Filesystem;
use Throwable;

final class PluginManagementLoader
{
    public function __construct(private readonly PluginPackageCache $cache)
    {
    }

    public function load(string $slug, string $version, ?string $expectedHash = null): LoadedMarketPlugin
    {
        $reader = new PluginManagementReader();

        return $this->loadPackage($slug, $version, $expectedHash, $reader, true);
    }

    /** @param array<string, mixed> $row */
    public function loadRuntime(array $row): LoadedMarketPlugin
    {
        $loaded = $this->loadPackage((string) $row['slug'], (string) $row['market_version'], (string) $row['package_hash'], new PluginManagementReader(), false);
        try {
            $snapshot = json_decode((string) $row['hooks_snapshot'], true);
            if ($row['entry_class'] !== $loaded->manifest['entry_class'] || !is_array($snapshot)) {
                throw new ApiException(ErrorCode::PluginManifestMismatch);
            }
            $actual = $loaded->plugin->hooks();
            sort($snapshot);
            sort($actual);
            if ($snapshot !== $actual) {
                throw new ApiException(ErrorCode::PluginManifestMismatch);
            }
            // ：路由快照与包内 routes()/domain() 的漂移同样按清单不一致处理。
            if (array_key_exists('routes_snapshot', $row) && $row['routes_snapshot'] !== null
                                                          && !PluginRouteService::snapshotMatches(PluginRouteService::decodeSnapshot($row['routes_snapshot']), $loaded->plugin)) {
                throw new ApiException(ErrorCode::PluginManifestMismatch);
            }
        } catch (Throwable $error) {
            $loaded->close();
            throw $error;
        }

        return $loaded;
    }

    private function loadPackage(string $slug, string $version, ?string $expectedHash, PluginManagementReader $reader, bool $management): LoadedMarketPlugin
    {
        try {
            $key      = PluginPackageKeys::manifestKey($slug, $version);
            $manifest = json_decode($management ? $reader->read($key) : Filesystem::disk('s3')->read($key), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        if (!is_array($manifest) || !isset($manifest['hooks']) || !is_array($manifest['hooks'])) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        foreach ($manifest['hooks'] as $hook) {
            if (!is_string($hook)) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }
        }
        try {
            PluginRegistry::assertKnownHooks($manifest['hooks']);
        } catch (InvalidArgumentException) {
            throw new ApiException(ErrorCode::PluginUnknownHook);
        }
        if (PluginManifestValidator::validate($manifest) !== [] || $manifest['slug'] !== $slug) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        $readFile = $management ? $reader->read(...) : static fn (string $key): string => Filesystem::disk('s3')->read($key);
        $root     = $this->cache->materialize($slug, $version, $expectedHash ?? (string) $manifest['package_hash'], $readFile, $manifest);
        if ($root === null) {
            throw new ApiException(ErrorCode::PluginPackageUnavailable);
        }
        PluginPackageClassBinding::bind($slug, $version, $manifest, $root);
        $prefix   = 'plugin_market\\' . $slug . '\\';
        $autoload = static function (string $class) use ($prefix, $root, $manifest): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relpath = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (!isset($manifest['files'][$relpath]) || !PluginFilePathGuard::isSafeRelpath($relpath)) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }
            $file = $root . DIRECTORY_SEPARATOR . $relpath;
            if (!PluginFilePathGuard::isContainedRealpath($file, $root)) {
                throw new ApiException(ErrorCode::PluginPackageUnavailable);
            }
            require_once $file;
        };
        spl_autoload_register($autoload, true, true);
        try {
            $class  = (string) $manifest['entry_class'];
            $plugin = new $class();
            if (!$plugin instanceof PluginInterface || PluginManifestConsistencyChecker::check($manifest, $plugin) !== []) {
                throw new ApiException(ErrorCode::PluginManifestMismatch);
            }
        } catch (ApiException $error) {
            spl_autoload_unregister($autoload);
            throw $error;
        } catch (Throwable) {
            spl_autoload_unregister($autoload);
            throw new ApiException(ErrorCode::PluginManifestMismatch);
        }

        return new LoadedMarketPlugin($plugin, $manifest, $root, $reader, $autoload);
    }
}
