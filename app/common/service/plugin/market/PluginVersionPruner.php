<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\service\ConfigService;
use Closure;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 对象存储里市场插件历史版本的回收。`plugin:prune-versions` 命令与版本切换成功后的同步回收共用。
 *
 * 对每个插件按版本号降序保留最近 `plugin_market.storage_keep_versions` 份（缺省 10，clamp 到 3~100；读取失败回落 10），
 * **当前 `plugin.market_version`（不论状态 0 / 1 / 2）永远保留**，且不占份数——所以保留集合 = 最新 N 份 ∪ 当前版本。
 * 其余版本按固定顺序删除：先删 `manifest/{version}.json`（之后该版本立即不可物化、不可回滚），再删 `files/{version}/` 整个前缀，
 * 最后删 `provenance/{version}.json`；这样中途失败留下的是「有文件无 manifest」的孤儿，而不是「有 manifest 缺文件」的坏版本。
 * 单个版本失败只记日志并继续下一个。
 *
 * 孤儿清理：`files/{version}/` 下有对象但没有对应 manifest、且版本号（时间戳）早于一小时前的，视为上传中断遗留，一并删除；
 * 一小时内的一律不动——上传的写入顺序是先 files 后 manifest，进行中的上传不能被误删。
 *
 * 不加分布式锁：删除是幂等的，两个节点同时跑只会重复删除已不存在的对象。
 */
final class PluginVersionPruner
{
    private const DEFAULT_KEEP = 10;

    private const MIN_KEEP = 3;

    private const MAX_KEEP = 100;

    /** 孤儿 `files/{version}/` 的宽限期（秒）。 */
    private const ORPHAN_GRACE_SECONDS = 3600;

    /** @var (Closure(string, string): void)|null */
    private ?Closure $deleter;

    /**
     * @param (Closure(string, string): void)|null $deleter 仅供测试：替换对象删除（kind = `file` | `directory`，key），可抛异常模拟失败；
     *                                                      缺省走对象存储
     */
    public function __construct(?Closure $deleter = null)
    {
        $this->deleter = $deleter;
    }

    /**
     * 回收全部插件。
     *
     * @return array{slugs: int, deleted_versions: int, deleted_orphans: int, failures: int}
     */
    public function pruneAll(): array
    {
        $total = ['slugs' => 0, 'deleted_versions' => 0, 'deleted_orphans' => 0, 'failures' => 0];

        foreach ($this->slugs() as $slug) {
            $result = $this->pruneSlug($slug);
            ++$total['slugs'];
            $total['deleted_versions'] += $result['deleted_versions'];
            $total['deleted_orphans']  += $result['deleted_orphans'];
            $total['failures']         += $result['failures'];
        }

        return $total;
    }

    /**
     * @return array{deleted_versions: int, deleted_orphans: int, failures: int}
     */
    public function pruneSlug(string $slug): array
    {
        $result = ['deleted_versions' => 0, 'deleted_orphans' => 0, 'failures' => 0];
        if (!PluginPackageKeys::isValidSlug($slug)) {
            return $result;
        }

        try {
            $versions = $this->manifestVersions($slug);
        } catch (Throwable $e) {
            Log::warning('plugin:prune-versions 列出 manifest 失败：slug=' . $slug . '，' . $e->getMessage());
            ++$result['failures'];

            return $result;
        }

        rsort($versions);
        $keep    = array_slice($versions, 0, $this->storageKeepVersions());
        $current = $this->currentVersion($slug);
        if ($current !== null) {
            $keep[] = $current;
        }

        $deleted = [];
        foreach ($versions as $version) {
            if (in_array($version, $keep, true)) {
                continue;
            }
            try {
                $this->delete('file', PluginPackageKeys::manifestKey($slug, $version));
                $deleted[] = $version;
                $this->delete('directory', PluginPackageKeys::dirPrefix($slug) . '/files/' . $version . '/');
                $this->delete('file', PluginPackageKeys::provenanceKey($slug, $version));
                ++$result['deleted_versions'];
            } catch (Throwable $e) {
                Log::warning('plugin:prune-versions 回收版本失败：slug=' . $slug . '，version=' . $version . '，' . $e->getMessage());
                ++$result['failures'];
            }
        }

        // 孤儿：没有 manifest 的 files/{version}/。刚被上面删掉 manifest、files 却没删成的版本也在这里重试（它们早于宽限期）。
        try {
            $withManifest = array_values(array_diff($versions, $deleted));
            foreach ($this->filesVersions($slug) as $version) {
                if (in_array($version, $withManifest, true) || $this->versionTimestamp($version) >= time() - self::ORPHAN_GRACE_SECONDS) {
                    continue;
                }
                try {
                    $this->delete('directory', PluginPackageKeys::dirPrefix($slug) . '/files/' . $version . '/');
                    if (!in_array($version, $deleted, true)) {
                        ++$result['deleted_orphans'];
                    }
                } catch (Throwable $e) {
                    Log::warning('plugin:prune-versions 回收孤儿失败：slug=' . $slug . '，version=' . $version . '，' . $e->getMessage());
                    ++$result['failures'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('plugin:prune-versions 列出 files 失败：slug=' . $slug . '，' . $e->getMessage());
            ++$result['failures'];
        }

        return $result;
    }

    /** @return list<string> */
    private function slugs(): array
    {
        $slugs = [];
        foreach (Filesystem::disk('s3')->listContents(PluginPackageKeys::topPrefix() . '/', false) as $item) {
            $name = basename(rtrim((string) $item->path(), '/'));
            if ($item->isDir() && PluginPackageKeys::isValidSlug($name)) {
                $slugs[] = $name;
            }
        }
        sort($slugs);

        return $slugs;
    }

    /** @return list<string> */
    private function manifestVersions(string $slug): array
    {
        $versions = [];
        foreach (Filesystem::disk('s3')->listContents(PluginPackageKeys::dirPrefix($slug) . '/manifest/', false) as $item) {
            $name = basename((string) $item->path());
            if ($item->isFile() && str_ends_with($name, '.json') && PluginPackageKeys::isValidVersion(substr($name, 0, -5))) {
                $versions[] = substr($name, 0, -5);
            }
        }

        return $versions;
    }

    /** @return list<string> */
    private function filesVersions(string $slug): array
    {
        $versions = [];
        foreach (Filesystem::disk('s3')->listContents(PluginPackageKeys::dirPrefix($slug) . '/files/', false) as $item) {
            $name = basename(rtrim((string) $item->path(), '/'));
            if ($item->isDir() && PluginPackageKeys::isValidVersion($name)) {
                $versions[] = $name;
            }
        }

        return $versions;
    }

    private function versionTimestamp(string $version): int
    {
        $time = \DateTimeImmutable::createFromFormat('YmdHis', $version);

        return $time === false ? PHP_INT_MAX : $time->getTimestamp();
    }

    private function currentVersion(string $slug): ?string
    {
        try {
            $value = Db::name('plugin')->where('slug', $slug)->where('source', 'market')->value('market_version');
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && PluginPackageKeys::isValidVersion($value) ? $value : null;
    }

    /** `plugin_market.storage_keep_versions` 夹到 3~100；读取失败或不是整数回落 10。 */
    private function storageKeepVersions(): int
    {
        try {
            $value = app(ConfigService::class)->get('plugin_market')['storage_keep_versions'] ?? null;
        } catch (Throwable) {
            return self::DEFAULT_KEEP;
        }

        return is_int($value) ? max(self::MIN_KEEP, min(self::MAX_KEEP, $value)) : self::DEFAULT_KEEP;
    }

    private function delete(string $kind, string $key): void
    {
        if ($this->deleter !== null) {
            ($this->deleter)($kind, $key);

            return;
        }

        $disk = Filesystem::disk('s3');
        if ($kind === 'directory') {
            $disk->deleteDirectory($key);
        } else {
            $disk->delete($key);
        }
    }
}
