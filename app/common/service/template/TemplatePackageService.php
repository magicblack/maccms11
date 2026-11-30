<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\seo\SitemapObjectKeys;
use app\common\service\SitePresentationResolver;
use app\common\service\storage\ObjectWriteRetrier;
use app\common\service\TemplateListService;
use app\common\util\CacheKey;
use FilesystemIterator;
use League\Flysystem\FileAttributes;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 模板包目录浏览 + 在线编辑 + 广告位管理的编排层（阶段 19「模板/主题
 * 管理」计划任务包 TPL-1，设计文档第 3.1/3.2/3.5 节）。业务逻辑集中在
 * 这里，`app\admin\controller\TemplateFile`/`TemplateAds` 两个控制器
 * 只做「入参校验 → 调用本类 → 出参」。
 *
 * **内建包上的写入：覆盖层**：`{dir}` 是内建包（`theme/{dir}/`）时，本类的同名写操作（保存/删除文件、
 * 广告、回滚、设计器原地发布）只把**改动过的文件**写进新版本，manifest 保留键记下站点删掉的内建文件
 * （{@see DynamicTemplatePackRegistry::readOverlay()}）；其余文件在物化时从 `theme/{dir}/` 逐文件回落
 * （{@see DynamicTemplatePackCache}），所以代码发布对没改过的文件照样生效。relpath 逐字节保留（不重命名、不加前缀），
 * 包内互相引用的 `{% extends %}`/`{% include %}` 相对路径全部保持有效。此前的做法是第一次写入就把 `theme/{dir}/`
 * 整包复制一份（"提升"为动态包），之后整个包停在复制那一刻；{@see restoreBuiltin()} 清空对象存储站点数据以回到纯内建。
 * `publishFromFilesystem()`（设计器以版式重置，把 PB starter 整包写成目标包）的语义就是换掉整套主题，
 * 仍写完整版本。
 *
 * **跨包克隆例外**：上面「不改写源码」只对**同名**写入成立。
 * {@see publishFiles()} 以 A 为底写出**另一个名字** B（另存为新主题、AI 新建
 * 主题）时，A 的模板里写死的 `'A/html/...'` 前缀在 B 的 `DynamicPackTwigLoader`
 * 下剥不掉（它只剥 `B/`），新包启用即 LoaderError。此时 `.twig` 文件经
 * {@see rewritePackPrefix()} 把紧跟引号的 `A/` 改成 `B/`，其余文件不动。
 *
 * **每次写操作都产生一个全新不可变版本**（设计文档 3.1 节"版本不可变"
 * 原语）：未改动的文件用 `Filesystem::disk('s3')->copy()` 做对象存储
 * 侧的服务端复制（不经过 PHP 进程读写字节），只有被改动/新增的那一个
 * 文件真正走一次 `write()`。`current.json` 指针最后一步才切换，切换前
 * 任何一步失败都不会影响线上已生效的版本。
 *
 * **写审计**：`app\admin\middleware\AdminAuditLogger`（全局中间件）已经
 * 自动记录"谁在什么时候调用了这个端点"；本类在此之上于
 * `history/edits/{timestamp}_{relpath摘要}.{ext}` 额外保存一份"改动前
 * 的完整旧内容"快照（新建文件没有旧内容，不产生快照），供
 * {@see fileHistory()}/{@see rollbackFile()} 使用。
 */
final class TemplatePackageService
{
    public function __construct(
        private readonly TemplateListService $templateListService,
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
        private readonly ThemeGate $themeGate,
        private readonly CacheKey $cacheKey,
        private readonly SitePresentationResolver $sitePresentation,
        // ：版本写入（读当前 manifest + copy/write）包一层对象存储抖动重试。
        private readonly ObjectWriteRetrier $objectWrites,
        private readonly TemplateBuiltinSiteClearService $builtinSiteClear,
    ) {
    }

    /**
     * 后台管理的广告脚本目录：默认站点生效的 `template.ads_dir`，
     * 空或非法回落 `ads`——与前台 `{$maccms.path_ads}` 用的是同一个值。
     */
    public function adsDir(): string
    {
        return $this->sitePresentation->adsDirectory(null);
    }

    /**
     * 模板市场安装的写口：把已通过文件白名单与整包闸门的 `$files`（relpath => 内容）写成 `$dir` 的一个全新版本，
     * 并写 `provenance/{version}.json`。**不写 `current.json`、不动 `template.active`**——启用另走
     * {@see TemplateActivationService::activate()}（v10 同样是安装、启用两步）。同名动态包已存在时视为升级，旧版本原样保留。
     * 任何一步失败都尽力删掉本次已写的对象再抛（不留下没有 manifest 的半截版本）。
     *
     * @param array<string, string>  $files
     * @param array<string, mixed>   $provenance
     *
     * @return string 新版本号
     */
    public function installMarketVersion(string $dir, array $files, array $provenance): string
    {
        if (!TemplateListService::isValidName($dir) || str_starts_with($dir, '_') || $files === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $version  = self::nextVersion();
        $written  = [];
        $manifest = [];
        try {
            foreach ($files as $relpath => $content) {
                $relpath = (string) $relpath;
                if (!TemplateFilePathGuard::isSafeRelpath($relpath)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $written[] = TemplatePackageKeys::fileKey($dir, $version, $relpath);
                $this->writeObject($dir, $version, $relpath, $content);
                $manifest[$relpath] = ['hash' => hash('sha256', $content), 'size' => strlen($content), 'mtime' => time()];
            }
            $written[] = TemplatePackageKeys::provenanceKey($dir, $version);
            Filesystem::disk('s3')->write(
                TemplatePackageKeys::provenanceKey($dir, $version),
                (string) json_encode($provenance, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
            // manifest 最后写：版本「已安装」以 manifest 存在为准（启用、版本回收、listMarketInstalls 都这么判）。
            $written[] = TemplatePackageKeys::manifestKey($dir, $version);
            Filesystem::disk('s3')->write(
                TemplatePackageKeys::manifestKey($dir, $version),
                (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        } catch (Throwable $e) {
            foreach ($written as $key) {
                try {
                    Filesystem::disk('s3')->delete($key);
                } catch (Throwable) {
                }
            }

            throw $e;
        }

        $this->registry->invalidate();

        return $version;
    }

    /**
     * 对象存储里经模板市场装过的包：`dir => {version, catalog_item_id, name, catalog_version, installed_at}`，取每个 `dir`
     * 最新的、**manifest 仍存在**的 provenance（版本回收 #97 只删 manifest 与 files，留下的 provenance 不算已安装）。
     * 结果进 `template_pack` 域缓存（与动态包索引同域，安装与任何写口的 `invalidate()` 一并失效），列表请求不逐次遍历对象存储。
     *
     * @return array<string, array{version: string, catalog_item_id: string, name: string, catalog_version: string, installed_at: int}>
     */
    public function listMarketInstalls(): array
    {
        $key = $this->cacheKey->make('template_pack', '_', 'market_installs');
        /** @var array<string, array{version: string, catalog_item_id: string, name: string, catalog_version: string, installed_at: int}>|null $cached */
        $cached = $this->cacheKey->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $disk     = Filesystem::disk('s3');
        $installs = [];
        foreach ($disk->listContents(TemplatePackageKeys::topPrefix() . '/', false) as $top) {
            $dir = basename(rtrim((string) $top->path(), '/'));
            if (!$top->isDir() || !TemplateListService::isValidName($dir)) {
                continue;
            }
            $versions = [];
            foreach ($disk->listContents(TemplatePackageKeys::dirPrefix($dir) . '/provenance/', false) as $item) {
                $name = basename((string) $item->path());
                if ($item->isFile() && preg_match('/\A(\d{14}(?:-[0-9a-f]{8})?)\.json\z/', $name, $m) === 1) {
                    $versions[] = $m[1];
                }
            }
            rsort($versions);
            foreach ($versions as $version) {
                if (!$disk->fileExists(TemplatePackageKeys::manifestKey($dir, $version))) {
                    continue;
                }
                $decoded        = json_decode((string) $disk->read(TemplatePackageKeys::provenanceKey($dir, $version)), true);
                $decoded        = is_array($decoded) ? $decoded : [];
                $installs[$dir] = [
                    'version'         => $version,
                    'catalog_item_id' => (string) ($decoded['catalog_item_id'] ?? ''),
                    'name'            => (string) ($decoded['name'] ?? $dir),
                    'catalog_version' => (string) ($decoded['catalog_version'] ?? ''),
                    'installed_at'    => (int) ($decoded['installed_at'] ?? 0),
                ];

                break;
            }
        }
        ksort($installs);
        $this->cacheKey->put($key, $installs, 300);

        return $installs;
    }

    /**
     * 模板市场页「本地已安装」：内建包、已发布的动态包、
     * 经市场装过但还没启用的包（没有 `current.json`，不在 {@see TemplateListService::list()} 里；v10 装完就出现在本地列表）。
     * `name` 取 `info.ini` 的 `name`（没有用目录名），`version` 取 `info.ini` 的 `version`、没有时取市场安装记录的目录版本，都没有为 null。
     * `info.ini` 读当前生效版本；还没启用的市场包读最新已安装版本（对象存储单个对象）；内建包读 `theme/{dir}/info.ini`。
     *
     * @return list<array{dir: string, name: string, version: string|null}>
     */
    public function localTemplates(): array
    {
        try {
            $installs = $this->listMarketInstalls();
        } catch (Throwable $e) {
            Log::warning('模板市场本地列表读取安装记录失败：' . $e->getMessage());
            $installs = [];
        }
        $dirs = array_values(array_unique([...$this->templateListService->list(), ...array_keys($installs)]));
        sort($dirs);

        $items = [];
        foreach ($dirs as $dir) {
            $ini = $this->tryReadCurrent($dir, 'info.ini');
            if ($ini === null && isset($installs[$dir])) {
                try {
                    $ini = (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $installs[$dir]['version'], 'info.ini'));
                } catch (Throwable) {
                    $ini = null;
                }
            }
            $info    = self::infoIni($ini ?? '');
            $version = $info['version'] !== '' ? $info['version'] : ($installs[$dir]['catalog_version'] ?? '');
            $items[] = ['dir' => $dir, 'name' => $info['name'] !== '' ? $info['name'] : $dir, 'version' => $version !== '' ? $version : null];
        }

        return $items;
    }

    /**
     * 照 v10 `TemplateCloudService::readTemplateInfo()`（`:734-756`）：逐行 `键 = 值`（两侧去空白，制表符对齐也认），只取 `name` 与 `version`。
     *
     * @return array{name: string, version: string}
     */
    private static function infoIni(string $ini): array
    {
        $out = ['name' => '', 'version' => ''];
        foreach (preg_split('/\R/', $ini) ?: [] as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if ($key === 'name' || $key === 'version') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @return array<int, array{path: string, size: int, mtime: string, editable: bool}>
     */
    public function tree(string $dir): array
    {
        $this->assertDirExists($dir);

        $stats = $this->currentFileStats($dir);
        ksort($stats);
        $adsDir = $this->adsDir();

        $items = [];
        foreach ($stats as $relpath => $stat) {
            $items[] = [
                'path' => $relpath,
                'size' => $stat['size'],
                // ：照 v10 `Template::index()` 列修改时间。
                'mtime'    => date(DATE_ATOM, $stat['mtime']),
                'editable' => TemplateFilePathGuard::isEditable($relpath) || TemplateFilePathGuard::isAdsScript($relpath, $adsDir),
            ];
        }

        return $items;
    }

    /**
     * @return array{path: string, content: string, editable: bool, size: int}
     */
    public function readFile(string $dir, string $relpath): array
    {
        $this->assertDirExists($dir);
        $this->assertKnownRelpath($relpath);

        $content = $this->tryReadCurrent($dir, $relpath);
        if ($content === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return [
            'path'     => $relpath,
            'content'  => $content,
            'editable' => true,
            'size'     => strlen($content),
        ];
    }

    /**
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    public function saveFile(string $dir, string $relpath, string $content): array
    {
        $this->assertDirExists($dir);
        if (!TemplateFilePathGuard::isEditable($relpath)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (str_ends_with($relpath, '.twig')) {
            $gate = $this->themeGate->run($content);
            if (!$gate->passed) {
                throw new ApiException(ErrorCode::TemplateFileRejected, implode('; ', $gate->errors));
            }
        } elseif (TemplateEditContentGuard::hasServerCode($content)) {
            // ：js/xml/css 保存前拦服务端代码（照 v10 `info()` 保存前的黑名单）。
            throw new ApiException(ErrorCode::TemplateFileRejected);
        }

        return $this->writeVersion($dir, $relpath, $content, false);
    }

    /**
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    public function deleteFile(string $dir, string $relpath): array
    {
        $this->assertDirExists($dir);
        $this->assertKnownRelpath($relpath);

        if ($this->tryReadCurrent($dir, $relpath) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->writeVersion($dir, $relpath, null, true);
    }

    /**
     * `$adsDir` 为 null 时用 {@see adsDir()}（后台）；旧入口兼容层按站点传入自己的目录。
     *
     * @return array<int, array{name: string, path: string, size: int, mtime: string, url: ?string, script: string}>
     */
    public function listAds(string $dir, ?string $adsDir = null): array
    {
        $this->assertDirExists($dir);
        $adsDir ??= $this->adsDir();
        if (!TemplateListService::isValidName($adsDir)) {
            $adsDir = 'ads';
        }

        $items = [];
        foreach ($this->currentFileStats($dir) as $relpath => $stat) {
            if (!TemplateFilePathGuard::isSafeRelpath($relpath) || dirname($relpath) !== 'asset/' . $adsDir || !str_ends_with($relpath, '.js')) {
                continue;
            }
            $name    = basename($relpath, '.js');
            $items[] = [
                'name'  => $name,
                'path'  => $relpath,
                'size'  => $stat['size'],
                'mtime' => date(DATE_ATOM, $stat['mtime']),
                'url'   => $this->publicUrl($dir, $relpath),
                // 照 v10 广告页可复制的引用片段（`{$maccms.path_ads}` 指向同一个 ads_dir）。
                'script' => '<script src="{$maccms.path_ads}' . $name . '.js"></script>',
            ];
        }

        usort($items, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $items;
    }

    /**
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    public function saveAds(string $dir, string $name, string $content): array
    {
        $this->assertDirExists($dir);
        if (!TemplateFilePathGuard::isValidAdsName($name)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (TemplateEditContentGuard::hasServerCode($content)) {
            throw new ApiException(ErrorCode::TemplateFileRejected);
        }

        return $this->writeVersion($dir, TemplateFilePathGuard::adsRelpath($name, $this->adsDir()), $content, false);
    }

    /**
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    public function deleteAds(string $dir, string $name): array
    {
        $this->assertDirExists($dir);
        if (!TemplateFilePathGuard::isValidAdsName($name)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $relpath = TemplateFilePathGuard::adsRelpath($name, $this->adsDir());
        if ($this->tryReadCurrent($dir, $relpath) === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->writeVersion($dir, $relpath, null, true);
    }

    /**
     * @return array<int, array{timestamp: string, size: int}>
     */
    public function fileHistory(string $dir, string $relpath): array
    {
        $this->assertDirExists($dir);
        $this->assertKnownRelpath($relpath);

        $digest = self::relpathDigest($relpath);
        $prefix = TemplatePackageKeys::dirPrefix($dir) . '/history/edits/';

        $items = [];

        try {
            $listing = Filesystem::disk('s3')->listContents($prefix, false);
            foreach ($listing as $entry) {
                if (!$entry instanceof FileAttributes) {
                    continue;
                }
                $name = basename($entry->path());
                if (!str_contains($name, '_' . $digest . '.')) {
                    continue;
                }
                $timestamp = strstr($name, '_', true);
                if ($timestamp === false) {
                    continue;
                }
                $items[] = ['timestamp' => $timestamp, 'size' => (int) $entry->fileSize()];
            }
        } catch (Throwable) {
            return [];
        }

        usort($items, static fn (array $a, array $b): int => $b['timestamp'] <=> $a['timestamp']);

        return $items;
    }

    /**
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    public function rollbackFile(string $dir, string $relpath, string $timestamp): array
    {
        $this->assertDirExists($dir);
        $this->assertKnownRelpath($relpath);

        if (preg_match('/^\d{17}\z/', $timestamp) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ext = self::extensionOf($relpath);
        $key = TemplatePackageKeys::historyEditKey($dir, $timestamp, $relpath, $ext);

        try {
            $content = (string) Filesystem::disk('s3')->read($key);
        } catch (Throwable) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if (str_ends_with($relpath, '.twig')) {
            $gate = $this->themeGate->run($content);
            if (!$gate->passed) {
                throw new ApiException(ErrorCode::TemplateFileRejected, implode('; ', $gate->errors));
            }
        }

        return $this->writeVersion($dir, $relpath, $content, false);
    }

    // ------------------------------------------------------------------

    private function assertDirExists(string $dir): void
    {
        if (!TemplateListService::isValidName($dir)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$this->templateListService->exists($dir)) {
            throw new ApiException(ErrorCode::TemplateInvalid);
        }
    }

    private function assertKnownRelpath(string $relpath): void
    {
        if (!TemplateFilePathGuard::isEditable($relpath) && !TemplateFilePathGuard::isAdsScript($relpath, $this->adsDir())) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 当前生效内容的文件清单：relpath => {size, mtime}。动态包的 `mtime` 取 manifest（早期 manifest 没有时回落到
     * 该版本的发布时间），内建包取 `filemtime`；覆盖层版本是两者合起来（覆盖层优先，）。
     *
     * @return array<string, array{size: int, mtime: int}>
     */
    private function currentFileStats(string $dir): array
    {
        $state = $this->packState($dir);
        $stats = [];
        foreach ($state['builtin'] as $relpath => $absolutePath) {
            $size  = filesize($absolutePath);
            $mtime = filemtime($absolutePath);
            if ($size !== false && $mtime !== false) {
                $stats[$relpath] = ['size' => $size, 'mtime' => $mtime];
            }
        }

        if ($state['version'] !== null) {
            $publishedAt = (int) ($this->registry->currentPointer($dir)['published_at'] ?? 0);
            foreach ($state['manifest'] as $relpath => $entry) {
                $stats[$relpath] = ['size' => $entry['size'], 'mtime' => $entry['mtime'] ?? $publishedAt];
            }
        }

        return $stats;
    }

    private function tryReadCurrent(string $dir, string $relpath): ?string
    {
        $state = $this->packState($dir);
        if ($state['version'] !== null && ($state['overlay'] === null || isset($state['manifest'][$relpath]))) {
            try {
                return (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $state['version'], $relpath));
            } catch (Throwable) {
                return null;
            }
        }

        $absolute = $state['builtin'][$relpath] ?? null;
        if ($absolute === null || !is_file($absolute)) {
            return null;
        }

        $content = file_get_contents($absolute);

        return $content === false ? null : $content;
    }

    /**
     * 包的当前状态。`version`/`manifest`：对象存储里的当前生效版本（没有动态数据时为 `null`/`[]`）；
     * `overlay`：该版本是覆盖层时的元信息，否则 `null`；`builtin`：仍在生效的 `theme/{dir}/` 文件——没有动态数据时是
     * 全部内建文件，覆盖层时是去掉 `removed` 后的内建文件（同名的覆盖层文件优先，由调用方处理），整包副本时为空。
     *
     * @return array{version: ?string, manifest: array<string, array{hash: string, size: int, mtime?: int}>, overlay: array{removed: list<string>}|null, builtin: array<string, string>}
     */
    private function packState(string $dir): array
    {
        $version = $this->registry->exists($dir) ? $this->registry->currentVersion($dir) : null;
        if ($version === null) {
            return ['version' => null, 'manifest' => [], 'overlay' => null, 'builtin' => $this->walkBuiltin($dir)];
        }

        $overlay = $this->registry->readOverlay($dir, $version);

        return [
            'version'  => $version,
            'manifest' => $this->registry->readManifest($dir, $version) ?? [],
            'overlay'  => $overlay,
            'builtin'  => $overlay !== null ? array_diff_key($this->walkBuiltin($dir), array_flip($overlay['removed'])) : [],
        ];
    }

    /**
     * 「恢复为内建版本」：删掉对象存储 `templates/{dir}/` 全部站点数据，
     * 前台与后台编辑回落 `theme/{dir}/` 与 `public/theme/{dir}/` 内建文件；含主题设计草稿/历史、覆盖层、整包副本与
     * 站点新增文件。内建磁盘不动。
     *
     * @return array{dir: string, deleted_objects: int}
     */
    public function restoreBuiltin(string $dir): array
    {
        return $this->builtinSiteClear->clear($dir);
    }

    /**
     * 内建包上的站点改动：没有动态数据、或不是内建包时 `null`。`mode`：`overlay` 是覆盖层
     * （未改动的文件跟随代码更新），`copy` 是旧的整包副本（全部文件停在复制那一刻）。`files` 相对当前内建文件逐个比 sha256。
     *
     * @return array{mode: string, files: list<array{path: string, change: string}>}|null
     */
    public function siteChanges(string $dir): ?array
    {
        if ($this->templateListService->builtinPackRoot($dir) === null || !$this->registry->exists($dir)) {
            return null;
        }

        $state = $this->packState($dir);
        // manifest 读不到（对象存储抖动）时不报改动：否则整包副本的全部内建文件都会被算成 `removed`。
        if ($state['version'] === null || $this->registry->readManifest($dir, $state['version']) === null) {
            return null;
        }

        $builtin = $this->walkBuiltin($dir);
        $changes = [];
        foreach ($state['manifest'] as $path => $entry) {
            if (!isset($builtin[$path])) {
                $changes[$path] = 'added';
            } elseif (!hash_equals(self::plainHash($entry['hash']), (string) hash_file('sha256', $builtin[$path]))) {
                $changes[$path] = 'modified';
            }
        }
        $removed = $state['overlay'] !== null
            ? array_intersect($state['overlay']['removed'], array_keys($builtin))
            : array_diff(array_keys($builtin), array_keys($state['manifest']));
        foreach ($removed as $path) {
            $changes[$path] = 'removed';
        }
        ksort($changes);

        $files = [];
        foreach ($changes as $path => $change) {
            $files[] = ['path' => (string) $path, 'change' => $change];
        }

        return ['mode' => $state['overlay'] !== null ? 'overlay' : 'copy', 'files' => $files];
    }

    private static function plainHash(string $hash): string
    {
        return str_starts_with($hash, 'sha256:') ? substr($hash, 7) : $hash;
    }

    /**
     * 写入一个全新版本：除 `$relpath` 外的全部文件原样带过去（动态包走
     * 对象存储服务端 `copy()`，内建包走本地读取后 `write()` 一次），
     * `$removeOnly=false` 时把 `$newContent` 写进 `$relpath`；`true`
     * 时跳过（相当于删除该文件，manifest 里不再出现这一项）。
     *
     * @return array{dir: string, path: string, version: string, saved_at: int}
     */
    private function writeVersion(string $dir, string $relpath, ?string $newContent, bool $removeOnly): array
    {
        $result = $this->writeVersionFiles($dir, $dir, [$relpath => $removeOnly ? null : (string) $newContent], $relpath);

        return ['dir' => $dir, 'path' => $relpath, 'version' => $result['version'], 'saved_at' => $result['saved_at']];
    }

    /**
     * 可视化设计器发布的写口：以 `$sourceDir`
     * 的当前生效内容为底，写出 `$targetDir` 的一个全新版本，`$files`
     * （relpath => 内容）逐个覆盖/新增。`$targetDir === $sourceDir` 是
     * 「原地发布」，不同则是「另存为新主题」（`$targetDir` 在此之前不得
     * 存在，由调用方保证）。版本写入、`current.json` 最后切换、索引与页面
     * 缓存失效全部复用 {@see writeVersionFiles()}，不另写一套。
     *
     * 值为 `null` 的 relpath 表示在新版本里删除该文件（「以版式重置」清掉上一个版式独有的 starter 文件）。
     *
     * @param array<string, string|null> $files
     *
     * @return array{dir: string, version: string, saved_at: int}
     */
    public function publishFiles(string $sourceDir, string $targetDir, array $files): array
    {
        $this->assertDirExists($sourceDir);
        if (!TemplateListService::isValidName($targetDir)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($files) as $relpath) {
            if (!TemplateFilePathGuard::isSafeRelpath((string) $relpath)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $result = $this->writeVersionFiles($sourceDir, $targetDir, $files, null);

        return ['dir' => $targetDir, 'version' => $result['version'], 'saved_at' => $result['saved_at']];
    }

    /**
     * 以磁盘目录为底写出 `$targetDir` 新版本（v10 `copyDir(_shared/starter → theme/foo)` 的 v11 等价物）。
     * 源路径不必是 `theme/` 下的模板包名；`$files` 覆盖/追加相对路径内容。
     *
     * @param array<string, string> $files
     *
     * @return array{dir: string, version: string, saved_at: int}
     */
    public function publishFromFilesystem(string $sourceRootAbs, string $targetDir, array $files): array
    {
        if (!TemplateListService::isValidName($targetDir)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($files) as $relpath) {
            if (!TemplateFilePathGuard::isSafeRelpath((string) $relpath)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $real = realpath($sourceRootAbs);
        if ($real === false || !is_dir($real)) {
            throw new ApiException(ErrorCode::TemplateInvalid);
        }

        $result = $this->writeVersionFilesFromFilesystem($real, $targetDir, $files, null);

        return ['dir' => $targetDir, 'version' => $result['version'], 'saved_at' => $result['saved_at']];
    }

    /**
     * 版本写入的唯一实现：`$sourceDir` 当前生效内容里除 `$changes` 涉及的
     * relpath 外的文件原样带到 `$targetDir` 的新版本；`$changes` 里值为
     * `null` 的 relpath 视为删除，其余写入新内容。`$snapshotRelpath`
     * 非 null 时，把该 relpath 改动前的旧内容存进 `history/edits/`（在线
     * 编辑的「改动前快照」，单文件保存/删除/回滚才需要）。
     *
     * @param array<string, string|null> $changes
     *
     * @return array{version: string, saved_at: int}
     */
    private function writeVersionFiles(string $sourceDir, string $targetDir, array $changes, ?string $snapshotRelpath): array
    {
        // ：版本号与「改动前快照」的时间戳都在重试循环**外**算好——重试沿用同一个
        // `$newVersion`，所以写的还是同一批对象 key（覆盖写，幂等），不会因一次抖动多出第二个版本目录。
        $newVersion       = self::nextVersion();
        $historyTimestamp = $snapshotRelpath !== null ? self::historyTimestamp() : null;

        return $this->objectWrites->run(fn (): array => $this->writeVersionFilesAttempt(
            $sourceDir,
            $targetDir,
            $changes,
            $snapshotRelpath,
            $newVersion,
            $historyTimestamp,
        ));
    }

    /**
     * {@see writeVersionFiles()} 的单次尝试：包读取与全部对象写入都在里面，失败由外层重试。
     *
     * @param array<string, string|null> $changes
     *
     * @return array{version: string, saved_at: int}
     */
    private function writeVersionFilesAttempt(
        string $sourceDir,
        string $targetDir,
        array $changes,
        ?string $snapshotRelpath,
        string $newVersion,
        ?string $historyTimestamp,
    ): array {
        // ：跨包克隆时模板里写死的源包名前缀（`'default/html/...'`）必须改成目标包名，否则
        // `DynamicPackTwigLoader` 只剥目标包名前缀，新包启用即 LoaderError。同名写入不改写（订正 2 口径）。
        $rewritePrefix = $sourceDir !== $targetDir;
        $state         = $this->packState($sourceDir);
        $oldVersion    = $state['version'];
        // ：内建包（或它的覆盖层版本）上的同名写入只把改动过的文件写进新版本，其余文件留给物化时从
        // `theme/{dir}/` 回落——不再把整包复制一份，否则此后代码发布对这个包全部失效。跨包写入照旧写完整版本。
        $overlay = !$rewritePrefix && ($oldVersion === null || $state['overlay'] !== null);
        $removed = $state['overlay']['removed'] ?? [];

        $manifest        = [];
        $previousContent = null;

        foreach ($state['manifest'] as $path => $entry) {
            if (array_key_exists($path, $changes)) {
                if ($path === $snapshotRelpath && $oldVersion !== null) {
                    try {
                        $previousContent = (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($sourceDir, $oldVersion, $path));
                    } catch (Throwable) {
                        $previousContent = null;
                    }
                }

                continue;
            }

            if ($rewritePrefix && self::isTwig((string) $path) && $oldVersion !== null) {
                // 跨包克隆：`.twig` 读回改写包名前缀后再写，manifest 按改写后字节计。
                $bytes = self::rewritePackPrefix(
                    (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($sourceDir, $oldVersion, $path)),
                    $sourceDir,
                    $targetDir,
                );
                $this->writeObject($targetDir, $newVersion, $path, $bytes);
                $manifest[$path] = ['hash' => hash('sha256', $bytes), 'size' => strlen($bytes)] + (isset($entry['mtime']) ? ['mtime' => $entry['mtime']] : []);

                continue;
            }

            Filesystem::disk('s3')->copy(
                TemplatePackageKeys::fileKey($sourceDir, (string) $oldVersion, $path),
                TemplatePackageKeys::fileKey($targetDir, $newVersion, $path),
            );
            $manifest[$path] = $entry;
        }

        foreach ($state['builtin'] as $path => $absolutePath) {
            if (isset($state['manifest'][$path])) {
                // 覆盖层文件优先于同名内建文件（上面已经处理）。
                continue;
            }
            if (array_key_exists($path, $changes)) {
                if ($path === $snapshotRelpath) {
                    $previousContent = (string) file_get_contents($absolutePath);
                }

                continue;
            }
            if ($overlay) {
                continue;
            }

            $bytes = (string) file_get_contents($absolutePath);
            if ($rewritePrefix && self::isTwig((string) $path)) {
                $bytes = self::rewritePackPrefix($bytes, $sourceDir, $targetDir);
            }
            $this->writeObject($targetDir, $newVersion, $path, $bytes);
            // 以内建包为底写出完整版本（跨包另存）：修改时间沿用文件本身的 mtime（内容没变）。
            $manifest[$path] = ['hash' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mtime' => (int) filemtime($absolutePath)];
        }

        foreach ($changes as $path => $content) {
            $path = (string) $path;
            if ($content === null) {
                // 覆盖层上删掉一个内建文件：记墓碑，物化时从回落结果里去掉它。
                if ($overlay && $this->builtinAbsolutePath($sourceDir, $path) !== null) {
                    $removed[] = $path;
                }

                continue;
            }

            $removed = array_values(array_diff($removed, [$path]));
            if ($rewritePrefix && self::isTwig($path)) {
                $content = self::rewritePackPrefix($content, $sourceDir, $targetDir);
            }
            $this->writeObject($targetDir, $newVersion, $path, $content);
            // ：修改时间取存储里这个对象的修改时间（与对象存储的 LastModified 一致）。
            $manifest[$path] = ['hash' => hash('sha256', $content), 'size' => strlen($content), 'mtime' => $this->storedMtime($targetDir, $newVersion, $path)];
        }

        $savedAt = $this->commitVersion($targetDir, $newVersion, $manifest, $overlay ? $removed : null);

        if ($previousContent !== null && $snapshotRelpath !== null && $historyTimestamp !== null) {
            $ext = self::extensionOf($snapshotRelpath);
            Filesystem::disk('s3')->write(
                TemplatePackageKeys::historyEditKey($targetDir, $historyTimestamp, $snapshotRelpath, $ext),
                $previousContent,
            );
        }

        return ['version' => $newVersion, 'saved_at' => $savedAt];
    }

    /**
     * 写 manifest → 切 `current.json` → 失效索引与页面缓存。`$overlayRemoved` 非 null 时这个版本是覆盖层，
     * 站点删掉的内建文件记在 manifest 保留键里（{@see DynamicTemplatePackRegistry::readOverlay()}）。
     *
     * @param array<string, array{hash: string, size: int, mtime?: int}> $manifest
     * @param list<string>|null                                           $overlayRemoved
     */
    private function commitVersion(string $targetDir, string $newVersion, array $manifest, ?array $overlayRemoved): int
    {
        $document = $manifest;
        if ($overlayRemoved !== null) {
            $overlayRemoved = array_values(array_unique($overlayRemoved));
            sort($overlayRemoved);
            $document[DynamicTemplatePackRegistry::OVERLAY_KEY] = ['base' => 'builtin', 'removed' => $overlayRemoved];
        }

        Filesystem::disk('s3')->write(
            TemplatePackageKeys::manifestKey($targetDir, $newVersion),
            (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        $savedAt = time();
        Filesystem::disk('s3')->write(
            TemplatePackageKeys::currentKey($targetDir),
            (string) json_encode(['version' => $newVersion, 'published_at' => $savedAt], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        // 独立审核返工 R1：本方法是发布/保存/删除/回滚/提升五种操作唯一
        // 的写口，`current.json` 指针切换后立即失效 `template_pack` 整表
        // 索引缓存——见 DynamicTemplatePackRegistry 类文档，前台渲染路径
        // 只读这份索引，不再逐请求查对象存储。
        $this->registry->invalidate();
        $this->cacheInvalidation->invalidateForPack($targetDir);

        return $savedAt;
    }

    /**
     * @param array<string, string|null> $changes
     *
     * @return array{version: string, saved_at: int}
     */
    private function writeVersionFilesFromFilesystem(string $sourceRootAbs, string $targetDir, array $changes, ?string $snapshotRelpath): array
    {
        // 同上：版本号与快照时间戳在重试循环外算好，重试沿用同一 key。
        $newVersion       = self::nextVersion();
        $historyTimestamp = $snapshotRelpath !== null ? self::historyTimestamp() : null;

        return $this->objectWrites->run(fn (): array => $this->writeVersionFilesFromFilesystemAttempt(
            $sourceRootAbs,
            $targetDir,
            $changes,
            $snapshotRelpath,
            $newVersion,
            $historyTimestamp,
        ));
    }

    /**
     * {@see writeVersionFilesFromFilesystem()} 的单次尝试。
     *
     * @param array<string, string|null> $changes
     *
     * @return array{version: string, saved_at: int}
     */
    private function writeVersionFilesFromFilesystemAttempt(
        string $sourceRootAbs,
        string $targetDir,
        array $changes,
        ?string $snapshotRelpath,
        string $newVersion,
        ?string $historyTimestamp,
    ): array {
        $manifest        = [];
        $previousContent = null;

        foreach ($this->walkDirectory($sourceRootAbs) as $path => $absolutePath) {
            $bytes = (string) file_get_contents($absolutePath);
            if (array_key_exists($path, $changes)) {
                if ($path === $snapshotRelpath) {
                    $previousContent = $bytes;
                }

                continue;
            }

            $this->writeObject($targetDir, $newVersion, $path, $bytes);
            $manifest[$path] = ['hash' => hash('sha256', $bytes), 'size' => strlen($bytes)];
        }

        foreach ($changes as $path => $content) {
            if ($content === null) {
                continue;
            }

            $path = (string) $path;
            $this->writeObject($targetDir, $newVersion, $path, $content);
            $manifest[$path] = ['hash' => hash('sha256', $content), 'size' => strlen($content)];
        }

        Filesystem::disk('s3')->write(
            TemplatePackageKeys::manifestKey($targetDir, $newVersion),
            (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        $savedAt = time();
        Filesystem::disk('s3')->write(
            TemplatePackageKeys::currentKey($targetDir),
            (string) json_encode(['version' => $newVersion, 'published_at' => $savedAt], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        $this->registry->invalidate();

        if ($previousContent !== null && $snapshotRelpath !== null && $historyTimestamp !== null) {
            $ext = self::extensionOf($snapshotRelpath);
            Filesystem::disk('s3')->write(
                TemplatePackageKeys::historyEditKey($targetDir, $historyTimestamp, $snapshotRelpath, $ext),
                $previousContent,
            );
        }

        $this->cacheInvalidation->invalidateForPack($targetDir);

        return ['version' => $newVersion, 'saved_at' => $savedAt];
    }

    /**
     * @return array<string, string> relpath => absolute path
     */
    private function walkDirectory(string $packRoot): array
    {
        $realBase = realpath($packRoot);
        if ($realBase === false) {
            return [];
        }

        $prefix = $realBase . DIRECTORY_SEPARATOR;
        $files  = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realBase, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            $absolute = $fileInfo->getPathname();
            $real     = realpath($absolute);
            if ($real === false || !str_starts_with($real, $prefix)) {
                continue;
            }

            $relative = substr($real, strlen($prefix));
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            if (str_starts_with(basename($relative), '.')) {
                continue;
            }

            $files[$relative] = $real;
        }

        return $files;
    }

    /**
     * 把模板源码里**紧跟引号**的包名前缀 `'<from>/`、`"<from>/` 改成 `<to>`。
     *
     * 内建包按约定在 `extends`/`include`/`import`/`from`/`embed` 里写死自身包名（`theme/default` 共两百多处，全部在这几类
     * 标签里）；只匹配「引号 + 包名 + `/`」，`'defaultx/`、注释正文里不带引号的 `default/` 都不动。`$from === $to` 原样返回。
     */
    public static function rewritePackPrefix(string $content, string $from, string $to): string
    {
        if ($from === $to || $from === '') {
            return $content;
        }

        return (string) preg_replace('/([\'"])' . preg_quote($from, '/') . '\//', '${1}' . $to . '/', $content);
    }

    private static function isTwig(string $relpath): bool
    {
        return str_ends_with(strtolower($relpath), '.twig');
    }

    private function storedMtime(string $dir, string $version, string $relpath): int
    {
        try {
            return Filesystem::disk('s3')->lastModified(TemplatePackageKeys::fileKey($dir, $version, $relpath));
        } catch (Throwable) {
            return time();
        }
    }

    private function writeObject(string $dir, string $version, string $relpath, string $bytes): void
    {
        $mimeType = self::mimeTypeFor($relpath);
        Filesystem::disk('s3')->write(
            TemplatePackageKeys::fileKey($dir, $version, $relpath),
            $bytes,
            $mimeType !== null ? ['mimetype' => $mimeType] : [],
        );
    }

    private function publicUrl(string $dir, string $relpath): ?string
    {
        if (!$this->registry->exists($dir)) {
            return null;
        }

        $version = $this->registry->currentVersion($dir);
        if ($version === null) {
            return null;
        }

        $base = SitemapObjectKeys::publicBaseUrl();
        if ($base === null) {
            return null;
        }

        return $base . '/' . TemplatePackageKeys::fileKey($dir, $version, $relpath);
    }

    /**
     * 内建包（`theme/{dir}/`）的完整递归文件清单：relpath（`/` 分隔，
     * 不含前导 `/`）=> 绝对路径。复用 `TemplateListService::basePath()`
     * 同一个扫描根目录，且对每个候选文件都做 `realpath()` 容器化校验
     * （同 `ThemeRenderer::render()` 既定的纵深防御写法），跳过隐藏文件
     * （`.` 开头）与任何解析结果落在包目录之外的条目。
     *
     * @return array<string, string>
     */
    private function walkBuiltin(string $dir): array
    {
        $packRoot = $this->templateListService->builtinPackRoot($dir);
        if ($packRoot === null) {
            return [];
        }

        $prefix = $packRoot . DIRECTORY_SEPARATOR;
        $files  = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($packRoot, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }

            $absolute = $fileInfo->getPathname();
            $real     = realpath($absolute);
            if ($real === false || !str_starts_with($real, $prefix)) {
                continue;
            }

            $relative = substr($real, strlen($prefix));
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            if (str_starts_with(basename($relative), '.')) {
                continue;
            }

            $files[$relative] = $real;
        }

        return $files;
    }

    private function builtinAbsolutePath(string $dir, string $relpath): ?string
    {
        $realBase = realpath($this->templateListService->basePath());
        if ($realBase === false) {
            return null;
        }

        $prefix    = $realBase . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR;
        $candidate = $prefix . str_replace('/', DIRECTORY_SEPARATOR, $relpath);
        $real      = realpath($candidate);

        if ($real === false || !str_starts_with($real, $prefix)) {
            return null;
        }

        return $real;
    }

    private static function mimeTypeFor(string $relpath): ?string
    {
        if (str_ends_with($relpath, '.css')) {
            return 'text/css; charset=utf-8';
        }

        if (str_ends_with($relpath, '.js')) {
            return 'application/javascript; charset=utf-8';
        }

        return null;
    }

    private static function extensionOf(string $relpath): string
    {
        $ext = pathinfo($relpath, PATHINFO_EXTENSION);

        return $ext !== '' ? $ext : 'txt';
    }

    private static function relpathDigest(string $relpath): string
    {
        return substr(sha1($relpath), 0, 16);
    }

    /**
     * 单调递增（足够高概率）的版本号：`YmdHis` 时间戳 + 随机后缀——同一秒
     * 内连续多次保存（测试环境常见）不会撞号，且仍然按字典序大致对应
     * 发生时刻的先后（设计文档 3.1 节）。本包不依赖版本号的严格字典序
     * 排序做任何业务判断（`current.json` 指针直接记录，不靠比较版本号
     * 字符串找"最新"），因此随机后缀不影响正确性。
     */
    private static function nextVersion(): string
    {
        return date('YmdHis') . '-' . bin2hex(random_bytes(4));
    }

    /**
     * `history/edits/` 快照文件名的时间戳分量：`YmdHis`（14 位）+ 3 位
     * 毫秒（补足到 17 位）。纯秒级时间戳在测试环境里连续多次保存同一个
     * `relpath` 时会撞号（后一次快照静默覆盖前一次，history 列表因此
     * "凭空"少了一条，且与"每次覆盖前都应该有一份快照"这条设计承诺
     * 矛盾），毫秒粒度把这个窗口从"1 秒内两次保存都会撞"收窄到"同一
     * 毫秒内两次保存才会撞"，对人工操作与测试用例的实际时序都足够。
     */
    private static function historyTimestamp(): string
    {
        $milliseconds = (int) round((microtime(true) - floor(microtime(true))) * 1000);
        if ($milliseconds >= 1000) {
            $milliseconds = 999;
        }

        return date('YmdHis') . sprintf('%03d', $milliseconds);
    }
}
