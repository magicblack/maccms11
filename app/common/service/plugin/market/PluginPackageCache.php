<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\service\ConfigService;
use Closure;
use think\App;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 市场插件包的本地只读缓存层（阶段 19「插件在线安装」计划任务包 PLG-1，
 * 设计文档第 3.3 节）。写法直接照抄
 * `app\common\service\template\DynamicTemplatePackCache` 的"懒拉取 +
 * 原子改名"骨架，差异点见下。
 *
 * **不违反无状态铁律**：`runtime/` 是规范第四章明确豁免的临时目录，本类
 * 写入的内容完全是对象存储数据的只读镜像——节点重建后目录为空，下一次
 * 请求（无论是原节点重启后，还是全新节点第一次收到需要这个插件的请求）
 * 都会重新触发一次懒拉取，天然幂等、自愈，不构成"把状态写进节点本地
 * 磁盘"。这与 `DynamicTemplatePackCache` 类文档给出的论证完全一致，
 * 唯一区别是触发懒拉取的调用方从"主题渲染入口"换成了"插件自动加载器"
 * （见 `PluginMarketAutoloader`）。
 *
 * **与 `DynamicTemplatePackCache` 的三处差异**：
 * 1. `$version` 由调用方显式传入（自动加载器直查 `plugin` 表拿到
 *    `market_version` 后传进来），本类不含"解析当前版本"的逻辑——插件
 *    没有 `DynamicTemplatePackRegistry` 那样的 `current.json` 指针，
 *    `plugin` 表本身就是版本指针（见 `PluginPackageKeys` 类文档）。
 * 2. 本地缓存保留最近 **3** 个版本（模板包保留 2 个），设计文档 3.3 节
 *    明确给出的差异化取舍：插件更新频率更低、单包体积更小，多留一份
 *    历史版本的磁盘代价可以接受，换来更宽裕的"新版本物化失败时不至于
 *    连上一个能用的版本都没有"缓冲。
 * 3. 拉取每个文件后立即按 manifest 声明的 `sha256:` 哈希核对内容
 *    （`DynamicTemplatePackCache` 没有这一步）——插件是可执行代码，内容
 *    被污染/传输损坏的后果比模板文本更严重，这是"三种依赖故障形态"里
 *    "数据被污染"这一类在本类的具体落点：核对失败视同拉取失败，整包
 *    丢弃临时目录，不做部分物化，不 rename。
 *
 * **manifest 校验前置**：{@see materialize()} 先用
 * `PluginManifestValidator::validate()` 对 manifest 做结构性校验，任一
 * 项不合规就拒绝物化——校验发生在 `files` 遍历、任何文件被写入本地磁盘
 * 之前，全程没有 `require` 或实例化任何 `.php` 文件（安全边界见该
 * validator 类文档）。
 *
 * **relpath 安全**：manifest 校验里已经对每个 relpath 过
 * {@see PluginFilePathGuard::isSafeRelpath()}，落盘路径只由通过校验的
 * relpath 拼出；自动加载器 `require` 前还有一道 realpath 复核。
 *
 * **入口校验**：`$slug`/`$version` 先过 {@see PluginPackageKeys} 的白名单
 * （它们直接拼进本地目录名和对象存储 key），manifest 里的 `slug` 必须等于
 * 请求的 `$slug`；调用方传入 `$expectedPackageHash`（`plugin.package_hash`）
 * 时，manifest 的 `package_hash` 必须与之一致。「由 files 算出
 * package_hash」的算法不在本包（留给 PLG-4 签名市场），所以这里只做指纹
 * 字符串比对，不重算。
 *
 * **并发安全**：先写进一个随机后缀的临时目录，全部文件写完并核对哈希
 * 通过后 `rename()` 到最终目录名——`rename()` 在同一文件系统内是原子
 * 操作。设计文档明确"并发拉取不加锁"：内容不可变（版本号即路径）、
 * 幂等，多个并发请求各自拉一份、最终只有一次 `rename()` 生效，其余
 * 发现目标目录已存在则丢弃自己的临时目录，浪费一点带宽但没有副作用，
 * 换来不需要处理加锁/死锁的复杂度。
 *
 * **完成标记**：临时目录里最后写一个 {@see COMPLETE_MARKER} 文件，快速路径
 * 只认「版本目录存在且带这个标记」。没有标记的版本目录（旧实现遗留、裁剪
 * 删到一半被中断）先被原子改名为 `.del-*` 再清理，然后重新拉取，所以半成品
 * 目录能自愈，不会被当成可用缓存。裁剪删除同样是先 `rename` 成 `.del-*`
 * 再删内容：改名之后版本目录名立刻消失，不存在「目录还在、内容删了一半」
 * 的窗口。
 */
final class PluginPackageCache
{
    /**
     * 本地缓存保留的最近版本数的兜底默认值（设计文档 3.3 节：插件 N=3，模板包 N=2）。实际份数读 `plugin_market.cache_keep_versions`
     * ，读取失败或非法值回落到本常量。
     */
    private const KEEP_VERSIONS = 3;

    /**
     * 物化完成标记文件名。它不在 manifest 的 `files` 里，也不是合法的
     * `.php` 类文件，只表示「这个目录是整包写完、哈希核对通过后才改名过来
     * 的」。
     */
    private const COMPLETE_MARKER = '.complete';

    /** 遗留的 `.tmp-*` 临时目录超过这个秒数才会被清理，避免误删别的进程正在写的。 */
    private const STALE_TMP_SECONDS = 3600;

    /** @var (callable(string): mixed)|null */
    private $opcacheInvalidator;

    /**
     * @param (callable(string): mixed)|null $opcacheInvalidator 裁剪旧版本目录前对其中每个 `.php` 文件调用；缺省用 `opcache_invalidate($file, true)`
     *                                                           （函数不存在则跳过）。仅供测试注入记录型实现
     */
    public function __construct(private readonly App $app, ?callable $opcacheInvalidator = null)
    {
        $this->opcacheInvalidator = $opcacheInvalidator;
    }

    /**
     * 确保 `$slug` 的 `$version` 版本本地缓存存在并返回其真实路径；
     * slug/version 不合法、manifest 不合规、对象存储不可达、文件内容哈希
     * 核对失败等任一环节出错都返回 `null`——调用方（自动加载器）按"这个类
     * 找不到"处理，不抛 500。
     *
     * 注意：对象存储「挂起」（建连成功但不响应）不在这个降级范围内，
     * `try/catch` 接不住 PHP 超时致命错误，见设计文档实现记录。
     *
     * @param string|null $expectedPackageHash `plugin.package_hash`；非 null 时
     *                                         manifest 的 `package_hash` 必须与之
     *                                         一致，null 表示调用方没有可比对的值
     * @param \Closure(string): string|null $reader 仅供测试/管理端：按对象键读文件内容；生产默认 null 走 S3
     * @param array<string, mixed>|null $manifest 仅供测试/管理端：直接传入已解析的 manifest；生产默认 null
     * @param (Closure(string, string): void)|null $afterWriteBeforePublish 仅供测试：
     *                                                                    整包与完成标记已写入临时目录、原子发布前调用，参数为临时目录和最终目录；生产默认 null
     */
    public function materialize(string $slug, string $version, ?string $expectedPackageHash = null, ?\Closure $reader = null, ?array $manifest = null, ?Closure $afterWriteBeforePublish = null): ?string
    {
        if (!PluginPackageKeys::isValidSlug($slug) || !PluginPackageKeys::isValidVersion($version)) {
            Log::warning('PluginPackageCache::materialize() 拒绝：slug 或 version 不合法：slug=' . $slug . '，version=' . $version);

            return null;
        }

        $root = $this->versionRoot($slug, $version);

        if (is_dir($root) && !is_file($root . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER)) {
            // 目录在但没有完成标记：半成品，先隔离掉再重拉。
            Log::warning('PluginPackageCache::materialize() 发现没有完成标记的版本目录，隔离后重新拉取：slug=' . $slug . '，version=' . $version);
            $this->discardDirectory($root);
        }

        $manifestRaw = $manifest ?? $this->readManifest($slug, $version);
        if ($manifestRaw === null) {
            return null;
        }

        $errors = PluginManifestValidator::validate($manifestRaw);
        if ($errors !== []) {
            Log::warning('PluginPackageCache::materialize() 物化失败：manifest 结构校验不通过：slug=' . $slug . '，version=' . $version . '，errors=' . implode('; ', $errors));

            return null;
        }

        if ($manifestRaw['slug'] !== $slug) {
            Log::warning('PluginPackageCache::materialize() 物化失败：manifest 的 slug 与请求的 slug 不一致：slug=' . $slug . '，version=' . $version . '，manifest_slug=' . (string) $manifestRaw['slug']);

            return null;
        }

        if ($expectedPackageHash !== null && !hash_equals($expectedPackageHash, (string) $manifestRaw['package_hash'])) {
            Log::warning('PluginPackageCache::materialize() 物化失败：manifest 的 package_hash 与期望指纹不一致：slug=' . $slug . '，version=' . $version);

            return null;
        }

        /** @var array<string, array{hash: string, size: int}> $files */
        $files = $manifestRaw['files'];
        foreach ($files as $relpath => $_meta) {
            if (PluginPackageFileGuard::validate($relpath, '') !== null) {
                $this->discardDirectory($root);
                return null;
            }
        }

        if (is_file($root . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER)) {
            if (!self::matchesManifest($root, $files)) {
                Log::warning('PluginPackageCache::materialize() 缓存完整性校验失败：slug=' . $slug . '，version=' . $version);
                $this->discardDirectory($root);
                return null;
            }

            return realpath($root) ?: null;
        }

        $tmpRoot = $root . '.tmp-' . bin2hex(random_bytes(6));

        try {
            if (!mkdir($tmpRoot, 0755, true) && !is_dir($tmpRoot)) {
                throw new \RuntimeException("无法创建本地临时目录：{$tmpRoot}");
            }

            foreach ($files as $relpath => $meta) {
                $key     = PluginPackageKeys::fileKey($slug, $version, $relpath);
                $content = $reader !== null ? $reader($key) : Filesystem::disk('s3')->read($key);

                $expectedHash = substr($meta['hash'], strlen('sha256:'));
                $actualHash   = hash('sha256', $content);
                if (!hash_equals($expectedHash, $actualHash)) {
                    throw new \RuntimeException("文件内容哈希不匹配：{$relpath}");
                }
                if (strlen($content) !== $meta['size']) {
                    throw new \RuntimeException("文件大小与 manifest 声明不一致：{$relpath}");
                }

                $target = $tmpRoot . DIRECTORY_SEPARATOR . $relpath;
                $dir    = dirname($target);
                if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                    throw new \RuntimeException("无法创建本地缓存目录：{$dir}");
                }
                if (file_put_contents($target, $content) !== strlen($content)) {
                    throw new \RuntimeException("无法完整写入本地缓存文件：{$target}");
                }
                if (PluginPackageFileGuard::validate($relpath, $target) !== null) {
                    throw new \RuntimeException('插件文件未通过白名单检查');
                }
            }

            if (file_put_contents($tmpRoot . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER, $version) === false) {
                throw new \RuntimeException('无法写入完成标记');
            }
        } catch (Throwable $e) {
            Log::warning('PluginPackageCache::materialize() 物化失败，丢弃临时目录：slug=' . $slug . '，version=' . $version . '，' . $e->getMessage());
            self::removeDirectory($tmpRoot);

            return null;
        }

        if ($afterWriteBeforePublish !== null) {
            try {
                $afterWriteBeforePublish($tmpRoot, $root);
            } catch (Throwable $exception) {
                self::removeDirectory($tmpRoot);

                throw $exception;
            }
        }

        if (!@rename($tmpRoot, $root)) {
            // 并发拉取已经把正式目录建好了就不是失败——直接复用它；否则
            // 是真的改名失败（权限、跨文件系统等），必须留下痕迹。
            self::removeDirectory($tmpRoot);
            if (!is_file($root . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER)) {
                Log::warning('PluginPackageCache::materialize() 物化失败：临时目录改名为正式目录失败，且正式目录不存在或不完整：slug=' . $slug . '，version=' . $version);

                return null;
            }
        }

        $this->pruneOldVersions($slug, $version);

        if ($reader !== null) {
            if (!self::matchesManifest($root, $files)) {
                Log::warning('PluginPackageCache::materialize() 缓存完整性校验失败：slug=' . $slug . '，version=' . $version);
                return null;
            }
        }

        $real = realpath($root);

        return $real !== false ? $real : null;
    }

    /** 本节点本地缓存里是否已有该版本的完整物化目录（带完成标记）；版本列表的 `cached_locally` 用。 */
    public function isCached(string $slug, string $version): bool
    {
        return PluginPackageKeys::isValidSlug($slug) && PluginPackageKeys::isValidVersion($version)
                                                     && is_file($this->versionRoot($slug, $version) . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER);
    }

    /** @param array<string, array{hash: string, size: int}> $files */
    private static function matchesManifest(string $root, array $files): bool
    {
        if (!is_file($root . DIRECTORY_SEPARATOR . self::COMPLETE_MARKER)) {
            return false;
        }
        foreach ($files as $relpath => $meta) {
            $file = $root . DIRECTORY_SEPARATOR . $relpath;
            if (!is_file($file) || !PluginFilePathGuard::isContainedRealpath($file, $root)
                                || PluginPackageFileGuard::validate($relpath, $file) !== null
                                || filesize($file)                                   !== $meta['size']
                                || !hash_equals(substr($meta['hash'], 7), (string) hash_file('sha256', $file))) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function readManifest(string $slug, string $version): ?array
    {
        try {
            $raw = Filesystem::disk('s3')->read(PluginPackageKeys::manifestKey($slug, $version));
        } catch (Throwable $e) {
            Log::warning('PluginPackageCache::materialize() 读取 manifest 失败：slug=' . $slug . '，version=' . $version . '，' . $e->getMessage());

            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Log::warning('PluginPackageCache::materialize() manifest 不是合法 JSON 对象：slug=' . $slug . '，version=' . $version);

            return null;
        }

        return $decoded;
    }

    private function versionRoot(string $slug, string $version): string
    {
        return $this->packRoot($slug) . DIRECTORY_SEPARATOR . $version;
    }

    private function packRoot(string $slug): string
    {
        return $this->app->getRuntimePath() . 'plugin_packages' . DIRECTORY_SEPARATOR . $slug;
    }

    /**
     * 只保留最近 {@see KEEP_VERSIONS} 个版本目录（含刚物化的
     * `$keepVersion`），更早的才真正删除。版本号是 14 位 `date('YmdHis')`
     * （设计文档 3.2 节），按字典序降序排序即等价于按生成时间降序。
     * `$keepVersion` 无论排第几都必须保留：回滚到一个比本地已有的三个
     * 版本都更旧的版本时，刚物化的那个目录本身就是调用方马上要
     * `require` 的目标，不能被裁掉。
     *
     * 只有名字符合版本号格式的条目参与排序和删除；`.tmp-*`/`.del-*` 是
     * 内部临时目录，单独清理（遗留的过期 `.tmp-*`、`.del-*`）；其余不认识
     * 的条目原样不动。
     */
    private function pruneOldVersions(string $slug, string $keepVersion): void
    {
        $packRoot = $this->packRoot($slug);
        if (!is_dir($packRoot)) {
            return;
        }

        $entries = scandir($packRoot);
        if ($entries === false) {
            return;
        }

        $candidates = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $packRoot . DIRECTORY_SEPARATOR . $entry;
            if (str_contains($entry, '.del-')) {
                self::removeDirectory($path);
                continue;
            }
            if (str_contains($entry, '.tmp-')) {
                $mtime = @filemtime($path);
                if ($mtime !== false && time() - $mtime > self::STALE_TMP_SECONDS) {
                    self::removeDirectory($path);
                }
                continue;
            }
            if (PluginPackageKeys::isValidVersion($entry)) {
                $candidates[] = $entry;
            }
        }

        rsort($candidates);
        // 保留集合：刚物化的版本 + `plugin` 表里该插件当前的版本指针（回滚后指针可能比本地最新几份都旧，不能被别的版本的预热裁掉）
        // + 按降序补足到配置份数的其余版本。
        $pinned  = [$keepVersion];
        $current = $this->currentMarketVersion($slug);
        if ($current !== null && $current !== $keepVersion) {
            $pinned[] = $current;
        }
        $others = array_values(array_filter($candidates, static fn (string $e): bool => !in_array($e, $pinned, true)));
        $keep   = array_merge($pinned, array_slice($others, 0, max(0, $this->keepVersions() - count($pinned))));

        foreach ($candidates as $entry) {
            if (in_array($entry, $keep, true)) {
                continue;
            }
            $this->discardDirectory($packRoot . DIRECTORY_SEPARATOR . $entry);
        }
    }

    /**
     * `plugin_market.cache_keep_versions`；读取失败（数据库 / 缓存不可用，本类会在自动加载器里被 `new` 出来，不能因此让加载失败）
     * 或值不是 1~20 的整数一律回落 {@see KEEP_VERSIONS}。
     */
    private function keepVersions(): int
    {
        try {
            $value = app(ConfigService::class)->get('plugin_market')['cache_keep_versions'] ?? null;
        } catch (Throwable $e) {
            Log::warning('PluginPackageCache 读取 cache_keep_versions 失败，回落默认 ' . self::KEEP_VERSIONS . '：' . $e->getMessage());

            return self::KEEP_VERSIONS;
        }

        return is_int($value) && $value >= 1 && $value <= 20 ? $value : self::KEEP_VERSIONS;
    }

    /** `plugin` 表里该 slug 当前的 `market_version`；查询失败或没有值返回 null（忽略，不影响裁剪）。 */
    private function currentMarketVersion(string $slug): ?string
    {
        try {
            $value = Db::name('plugin')->where('slug', $slug)->where('source', 'market')->value('market_version');
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && PluginPackageKeys::isValidVersion($value) ? $value : null;
    }

    /**
     * 先把目录原子改名成同级 `.del-*` 再清理内容：改名之后原目录名立刻
     * 消失，不会有别的请求看到「目录还在但内容已删一半」的中间态；清理被
     * 中断也只会留下 `.del-*`，下一次裁剪会清掉。改名失败（例如别的进程
     * 已经处理了）就什么也不做。
     */
    private function discardDirectory(string $path): void
    {
        $this->invalidateOpcache($path);

        $quarantine = $path . '.del-' . bin2hex(random_bytes(6));
        if (!@rename($path, $quarantine)) {
            return;
        }

        self::removeDirectory($quarantine);
    }

    /**
     * 目录改名删除之前，对其中每个 `.php` 文件做 `opcache_invalidate`：版本即路径，陈旧字节码不会影响正确性，这一步只是避免 OPcache 内部表
     * 堆积已不存在的路径（设计文档 3.3 节）。失败一律忽略。
     */
    private function invalidateOpcache(string $path): void
    {
        $invalidate = $this->opcacheInvalidator ?? (function_exists('opcache_invalidate') ? static fn (string $file): bool => @opcache_invalidate($file, true) : null);
        if ($invalidate === null || !is_dir($path)) {
            return;
        }

        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $invalidate($file->getPathname());
                }
            }
        } catch (Throwable) {
            // 尽力而为
        }
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            if (is_file($path)) {
                @unlink($path);
            }

            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeDirectory($path . DIRECTORY_SEPARATOR . $entry);
        }

        @rmdir($path);
    }
}
