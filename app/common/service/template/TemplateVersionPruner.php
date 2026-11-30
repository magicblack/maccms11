<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\service\ConfigService;
use app\common\service\TemplateListService;
use Closure;
use think\App;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 对象存储里动态模板包历史版本的回收。
 * `template:prune-versions` 命令使用；`TemplatePackageService::writeVersion()` 每次保存/删除/回滚/发布都会写出一个新版本，
 * 不回收就会无限增长。
 *
 * 对每个动态包按版本号降序保留最近 `template.storage_keep_versions` 份（缺省 10，夹到 3~100；读取失败回落 10），
 * **`current.json` 指向的版本永远保留**且不占份数——保留集合 = 最新 N 份 ∪ 当前版本。其余版本按固定顺序删除：先删
 * `manifest/{version}.json`（之后该版本立即不可物化），再删 `files/{version}/` 整个前缀；这样中途失败留下的是「有文件无 manifest」
 * 的孤儿，而不是「有 manifest 缺文件」的坏版本。单个版本失败只记日志并继续下一个。
 *
 * 版本号是 `YmdHis-8 位十六进制`（`TemplatePackageService::nextVersion()`），同一秒内两个版本的字典序不一定等于写入先后——
 * 这只影响「同一秒内的两份谁算新」，不影响正确性（当前版本由 `current.json` 直接给出，不靠比较）。
 *
 * 孤儿清理：`files/{version}/` 下有对象但没有 manifest、且版本时间戳早于一小时前的，视为写入中断遗留；一小时内的不动——
 * 写入顺序是先 files、再 manifest、最后 `current.json`，进行中的写入不能被误删。
 *
 * **读不到当前指针就整包跳过**：`current.json` 存在但读取失败（对象存储抖动）时，不知道哪个版本是当前，不能冒险删除，记失败并跳到下一个包。
 * `history/`（在线编辑旧内容快照、设计器发布快照）、`draft.json`、`published.json` 不在回收范围内，本命令不碰。
 *
 * 不加分布式锁：删除是幂等的，两个节点同时跑只会重复删除已不存在的对象。
 */
final class TemplateVersionPruner
{
    private const DEFAULT_KEEP = 10;

    private const MIN_KEEP = 3;

    private const MAX_KEEP = 100;

    /** 孤儿 `files/{version}/` 的宽限期（秒）。 */
    private const ORPHAN_GRACE_SECONDS = 3600;

    private const VERSION_PATTERN = '/^\d{14}-[0-9a-f]{8}$/';

    /** @var (Closure(string, string): void)|null */
    private ?Closure $deleter;

    /**
     * @param (Closure(string, string): void)|null $deleter 仅供测试：替换对象删除（kind = `file` | `directory`，key），可抛异常模拟失败；缺省走对象存储
     */
    public function __construct(private readonly App $app, ?Closure $deleter = null)
    {
        $this->deleter = $deleter;
    }

    /**
     * @return array{packs: int, deleted_versions: int, deleted_orphans: int, failures: int}
     */
    public function pruneAll(): array
    {
        $total = ['packs' => 0, 'deleted_versions' => 0, 'deleted_orphans' => 0, 'failures' => 0];

        try {
            $dirs = $this->packDirs();
        } catch (Throwable $e) {
            Log::warning('template:prune-versions 列出模板包失败：' . $e->getMessage());
            ++$total['failures'];

            return $total;
        }

        foreach ($dirs as $dir) {
            $result = $this->pruneDir($dir);
            ++$total['packs'];
            $total['deleted_versions'] += $result['deleted_versions'];
            $total['deleted_orphans']  += $result['deleted_orphans'];
            $total['failures']         += $result['failures'];
        }

        return $total;
    }

    /**
     * @return array{deleted_versions: int, deleted_orphans: int, failures: int}
     */
    public function pruneDir(string $dir): array
    {
        $result = ['deleted_versions' => 0, 'deleted_orphans' => 0, 'failures' => 0];
        if (!TemplateListService::isValidName($dir)) {
            return $result;
        }

        try {
            $current  = $this->currentVersion($dir);
            $versions = $this->manifestVersions($dir);
        } catch (Throwable $e) {
            Log::warning('template:prune-versions 读取版本信息失败，整包跳过：dir=' . $dir . '，' . $e->getMessage());
            ++$result['failures'];

            return $result;
        }

        rsort($versions);
        $keep = array_slice($versions, 0, $this->storageKeepVersions());
        if ($current !== null) {
            $keep[] = $current;
        }

        $deleted = [];
        foreach ($versions as $version) {
            if (in_array($version, $keep, true)) {
                continue;
            }
            try {
                $this->delete('file', TemplatePackageKeys::manifestKey($dir, $version));
                $deleted[] = $version;
                $this->delete('directory', TemplatePackageKeys::dirPrefix($dir) . '/files/' . $version . '/');
                ++$result['deleted_versions'];
            } catch (Throwable $e) {
                Log::warning('template:prune-versions 回收版本失败：dir=' . $dir . '，version=' . $version . '，' . $e->getMessage());
                ++$result['failures'];
            }
        }

        // 孤儿：没有 manifest 的 files/{version}/。刚被上面删掉 manifest、files 却没删成的版本也在这里重试（它们早于宽限期）。
        try {
            $withManifest = array_values(array_diff($versions, $deleted));
            foreach ($this->filesVersions($dir) as $version) {
                if (in_array($version, $withManifest, true) || $this->versionTimestamp($version) >= time() - self::ORPHAN_GRACE_SECONDS) {
                    continue;
                }
                try {
                    $this->delete('directory', TemplatePackageKeys::dirPrefix($dir) . '/files/' . $version . '/');
                    if (!in_array($version, $deleted, true)) {
                        ++$result['deleted_orphans'];
                    }
                } catch (Throwable $e) {
                    Log::warning('template:prune-versions 回收孤儿失败：dir=' . $dir . '，version=' . $version . '，' . $e->getMessage());
                    ++$result['failures'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('template:prune-versions 列出 files 失败：dir=' . $dir . '，' . $e->getMessage());
            ++$result['failures'];
        }

        return $result;
    }

    /** @return list<string> */
    private function packDirs(): array
    {
        $dirs = [];
        foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::topPrefix() . '/', false) as $item) {
            $name = basename(rtrim((string) $item->path(), '/'));
            if ($item->isDir() && TemplateListService::isValidName($name)) {
                $dirs[] = $name;
            }
        }
        sort($dirs);

        return $dirs;
    }

    /** `current.json` 的版本；文件不存在返回 null，读取失败 / 内容不合法抛异常（调用方整包跳过）。 */
    private function currentVersion(string $dir): ?string
    {
        $disk = Filesystem::disk('s3');
        $key  = TemplatePackageKeys::currentKey($dir);
        if (!$disk->fileExists($key)) {
            return null;
        }

        $decoded = json_decode((string) $disk->read($key), true);
        $version = is_array($decoded) ? ($decoded['version'] ?? null) : null;
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new \RuntimeException('current.json 内容不合法');
        }

        return $version;
    }

    /** @return list<string> */
    private function manifestVersions(string $dir): array
    {
        $versions = [];
        foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::dirPrefix($dir) . '/manifest/', false) as $item) {
            $name = basename((string) $item->path());
            if ($item->isFile() && str_ends_with($name, '.json') && preg_match(self::VERSION_PATTERN, substr($name, 0, -5)) === 1) {
                $versions[] = substr($name, 0, -5);
            }
        }

        return $versions;
    }

    /** @return list<string> */
    private function filesVersions(string $dir): array
    {
        $versions = [];
        foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::dirPrefix($dir) . '/files/', false) as $item) {
            $name = basename(rtrim((string) $item->path(), '/'));
            if ($item->isDir() && preg_match(self::VERSION_PATTERN, $name) === 1) {
                $versions[] = $name;
            }
        }

        return $versions;
    }

    private function versionTimestamp(string $version): int
    {
        $time = \DateTimeImmutable::createFromFormat('YmdHis', substr($version, 0, 14));

        return $time === false ? PHP_INT_MAX : $time->getTimestamp();
    }

    /** `template.storage_keep_versions` 夹到 3~100；读取失败或不是整数回落 10。 */
    private function storageKeepVersions(): int
    {
        try {
            $value = $this->app->make(ConfigService::class)->get('template')['storage_keep_versions'] ?? null;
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
