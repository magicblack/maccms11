<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\service\ConfigService;
use app\common\service\TemplateListService;
use think\App;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 动态模板包的本地只读缓存层（阶段 19「模板/主题管理」计划任务包 TPL-1，
 * 设计文档第 3.1 节「本地只读缓存与热切换」）。
 *
 * Twig `FilesystemLoader` 需要一个磁盘路径，而动态模板包的权威副本在
 * 对象存储——本类负责"请求到达时把当前版本的文件懒拉取到
 * `runtime/theme_packages/{dir}/{version}/`，交给 `ThemeRenderer` 当作
 * 普通本地目录使用"。
 *
 * **不违反无状态铁律**：`runtime/` 是规范第四章明确豁免的临时目录，本类
 * 写入的内容完全是对象存储数据的只读镜像——节点重建后目录为空，下一次
 * 请求会重新触发一次懒拉取，天然幂等，不构成"把状态写进节点本地磁盘"。
 *
 * **按 `{version}` 分目录天然做到缓存失效**：设计文档已指出这一点——
 * 版本号变化时目标目录名跟着变化，旧版本目录不会被新请求命中，不需要
 * 任何显式 purge 逻辑。本类额外做一步"自我清理"：每次成功物化一个新
 * 版本后，只保留同一个 `{dir}` 下"当前版本"与"上一个版本"两份本地
 * 目录，更早的版本才真正删除（{@see pruneOtherVersions()}）；份数是 `template.cache_keep_versions`。
 *
 * **独立审核返工 R3（2026-09-25）**：首版物化完新版本后立即删光其它全部
 * 本地版本目录——如果同一节点上有并发请求正在用旧版本渲染
 * （Twig `{% extends %}`/`{% include %}` 是渲染过程中才去读被引用文件，
 * 不是渲染开始那一刻就把整包内容读完），会在渲染中途读不到刚被删掉的
 * 文件，报 Twig `LoaderError`。改为"保留当前版本 + 上一个版本，只清更
 * 早的"：任何正在使用"上一个版本"渲染的并发请求不受影响，磁盘占用的
 * 代价是最多同时留两份（模板包体积量级同 `ThemeGate` 类文档描述的
 * "几十个文件、每个几 KB～几十 KB 文本"，可接受）。
 *
 * **并发安全**：先写进一个随机后缀的临时目录，全部文件写完后
 * `rename()` 到最终目录名——`rename()` 在同一文件系统内是原子操作，
 * 并发请求要么看到"目录还不存在"（触发各自的懒拉取，重复拉取但结果
 * 一致，无副作用）要么看到"目录已完整存在"，不会看到半成品目录。
 *
 * **独立审核返工 R2（2026-09-25）：manifest 的 relpath 纵深防御**：
 * manifest 来自对象存储，写入侧（`TemplatePackageService`）已经用
 * `TemplateFilePathGuard` 白名单校验过 relpath 才允许写入，但本类不
 * 应该信任"对象存储里读到的值天然安全"——{@see materialize()} 在真正
 * 把 relpath 拼进本地文件系统路径之前，逐条重新过
 * `TemplateFilePathGuard::isSafeRelpath()`（拒绝 `..`、绝对路径、
 * 反斜杠等），任一条不合规就整包拒绝物化（不做部分物化）并记日志，
 * 调用方按既有口径回退 JSON。
 *
 * **覆盖层版本**：内建包上的同名写入只存站点改动过的文件（{@see DynamicTemplatePackRegistry::readOverlay()}）。
 * 这类版本先照常拉到 `{version}/`，并写一个 `.overlay.json` 标记（含站点删掉的内建文件 `removed`）；返回给调用方的是合成目录
 * `{version}@{fp}/`：`theme/{dir}/` 全部文件 → 叠上覆盖层文件 → 删掉 `removed`。`fp` 是内建包文件清单（relpath、大小、修改时间）
 * 的摘要，代码发布后它变化，下一次请求合成新目录，旧目录按下面的保留规则清理——这样 `theme/{dir}/` 的更新能到达覆盖层包，
 * 而调用方（`ThemeRenderer`、`ThemePackAsset`、`asset()`）照旧把返回值当成一个完整的包根。判断是否覆盖层只看本地标记，
 * 计算 `fp` 只 stat 本地文件，渲染路径不新增对象存储访问。
 */
final class DynamicTemplatePackCache
{
    /** 覆盖层版本在本地物化目录里的标记文件（点开头：包内文件遍历一律跳过隐藏文件）。 */
    private const OVERLAY_MARKER = '.overlay.json';

    /** 合成目录里记录合成时刻（微秒）的文件，回收时按它排新旧——目录 mtime 只有秒级，同一秒内合成两次分不出先后。 */
    private const COMPOSED_AT = '.composed-at';

    /** 本地缓存保留份数的下限与兜底默认值（当前版本 + 上一个版本，见 R3）。 */
    private const KEEP_VERSIONS = 2;

    public function __construct(private readonly App $app, private readonly DynamicTemplatePackRegistry $registry)
    {
    }

    /**
     * 确保当前版本的本地缓存存在并返回其真实路径；`$dir` 不是一个当前
     * 有效的动态模板包（没有 `current.json`，或对象存储在物化过程中变得
     * 不可达）时返回 `null`——调用方（`ThemeRenderer`）按既有口径回退
     * JSON 输出，不抛 500。
     */
    public function materialize(string $dir): ?string
    {
        $version = $this->registry->currentVersion($dir);
        if ($version === null) {
            return null;
        }

        return $this->materializeVersion($dir, $version);
    }

    /** ：内建包清空站点数据后丢弃本节点 `runtime/theme_packages/{dir}/`。 */
    public function discardLocalPack(string $dir): void
    {
        if (!TemplateListService::isValidName($dir)) {
            return;
        }
        foreach ($this->packRoots($dir) as $packRoot) {
            if (is_dir($packRoot)) {
                self::removeDirectory($packRoot);
            }
        }
    }

    /**
     * 与 {@see materialize()} 同一实现，只是版本由参数给定。
     * 物化时逐个文件核对 manifest 声明的 sha256 与大小，对不上整包拒绝（对象存储里的内容被篡改 / 损坏时不会装出半个坏包）。
     * `$prune=false` 时不清理其它本地版本——启用流程在指针切换**之前**预热，此刻本地还在用的旧版本不能被清掉。
     */
    public function materializeVersion(string $dir, string $version, bool $prune = true): ?string
    {
        $raw = $this->materializeRaw($dir, $version, $prune);
        if ($raw === null || !is_file($raw . DIRECTORY_SEPARATOR . self::OVERLAY_MARKER)) {
            return $raw;
        }

        return $this->composeOverlay($dir, $version, $raw, $prune);
    }

    /** 对象存储里这个版本的文件原样落到 `{version}/`（覆盖层版本只有覆盖层文件 + 标记）。 */
    private function materializeRaw(string $dir, string $version, bool $prune): ?string
    {
        $root = $this->versionRoot($dir, $version);
        if (is_dir($root)) {
            $real = realpath($root);

            return $real !== false ? $real : null;
        }

        $manifest = $this->registry->readManifest($dir, $version);
        if ($manifest === null) {
            return null;
        }

        // 独立审核返工 R2：manifest 的 relpath 来自对象存储（下一步会被
        // 直接拼进本地文件系统路径写文件），必须按纵深防御逐条重新过
        // `TemplateFilePathGuard::isSafeRelpath()`——写入侧（`TemplatePackageService`）
        // 已经用同一个白名单校验过 relpath 才允许写入，理论上对象存储里
        // 不会出现不合规的 relpath，但本类读到的是"对象存储当时给的原始
        // 值"，不应该信任它天然安全（同 `DynamicTemplatePackRegistry::
        // list()` 对目录名"理论上不会不合规、仍然复核一遍"的既定处置
        // 方式）。任一条不合规，整包物化失败（不做部分物化——半份模板包
        // 比完全没有更危险，渲染时缺文件会報 Twig `LoaderError`，比明确
        // 回退 JSON 更难排查），记日志，调用方按既有口径回退 JSON。
        foreach (array_keys($manifest) as $relpath) {
            if (!TemplateFilePathGuard::isSafeRelpath($relpath)) {
                Log::warning("DynamicTemplatePackCache::materialize() 物化失败：manifest 内出现不安全的 relpath，整包拒绝物化：dir={$dir}，version={$version}，relpath={$relpath}");

                return null;
            }
        }

        $tmpRoot = $root . '.tmp-' . bin2hex(random_bytes(6));

        try {
            foreach (array_keys($manifest) as $relpath) {
                $content = Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $version, $relpath));
                $entry   = $manifest[$relpath];
                if (strlen($content) !== $entry['size'] || !hash_equals(preg_replace('/^sha256:/', '', $entry['hash']) ?? '', hash('sha256', $content))) {
                    throw new \RuntimeException("文件内容与 manifest 声明的哈希 / 大小不一致：{$relpath}");
                }
                $target = $tmpRoot . DIRECTORY_SEPARATOR . $relpath;
                $dir2   = dirname($target);
                if (!is_dir($dir2) && !mkdir($dir2, 0755, true) && !is_dir($dir2)) {
                    throw new \RuntimeException("无法创建本地缓存目录：{$dir2}");
                }
                if (file_put_contents($target, $content) === false) {
                    throw new \RuntimeException("无法写入本地缓存文件：{$target}");
                }
            }
            $overlay = $this->registry->readOverlay($dir, $version);
            if ($overlay !== null) {
                if (!is_dir($tmpRoot) && !mkdir($tmpRoot, 0755, true) && !is_dir($tmpRoot)) {
                    throw new \RuntimeException("无法创建本地缓存目录：{$tmpRoot}");
                }
                if (file_put_contents($tmpRoot . DIRECTORY_SEPARATOR . self::OVERLAY_MARKER, (string) json_encode($overlay, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
                    throw new \RuntimeException('无法写入覆盖层标记');
                }
            }
        } catch (Throwable $e) {
            Log::warning("DynamicTemplatePackCache::materialize() 物化失败，回落调用方既有降级口径：dir={$dir}，version={$version}，" . $e->getMessage());
            self::removeDirectory($tmpRoot);

            return null;
        }

        if (!@rename($tmpRoot, $root)) {
            // 并发请求已经把正式目录建好了——这不是失败，直接复用它，
            // 丢弃本次临时目录即可。
            self::removeDirectory($tmpRoot);
        }

        if ($prune) {
            $this->pruneOtherVersions($dir, $version);
        }

        $real = realpath($root);

        return $real !== false ? $real : null;
    }

    private function versionRoot(string $dir, string $version): string
    {
        return $this->packRoot($dir) . DIRECTORY_SEPARATOR . $version;
    }

    private function packRoot(string $dir): string
    {
        return $this->app->getRuntimePath() . 'theme_packages' . DIRECTORY_SEPARATOR . $dir;
    }

    /**
     * 多应用模式下 `getRuntimePath()` 已带应用名（`runtime/admin/`、`runtime/web/`），
     * 同一个节点每个应用各有一份物化副本；清空内建站点数据时必须一起丢掉，
     * 否则 web 应用仍留着被删除的覆盖层目录。
     *
     * @return list<string>
     */
    private function packRoots(string $dir): array
    {
        $roots   = [$this->packRoot($dir)];
        $runtime = rtrim($this->app->getRootPath() . 'runtime', DIRECTORY_SEPARATOR);
        $roots[] = $runtime . DIRECTORY_SEPARATOR . 'theme_packages' . DIRECTORY_SEPARATOR . $dir;
        foreach (glob($runtime . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $appRuntime) {
            $roots[] = $appRuntime . DIRECTORY_SEPARATOR . 'theme_packages' . DIRECTORY_SEPARATOR . $dir;
        }

        return array_values(array_unique($roots));
    }

    /**
     * 独立审核返工 R3：只清理"当前版本"与"上一个版本"之外的更早版本，
     * 不再物化完新版本就立即把旧版本删光。原实现物化新版本后立即删除
     * 同一个 `{dir}` 下全部其它本地版本目录——同一节点上如果有并发请求
     * 正在用旧版本渲染（Twig `{% extends %}`/`{% include %}` 会在渲染期间
     * 才去读被引用文件的内容，不是渲染开始时一次性读完），会在渲染过程
     * 中途读不到刚被删掉的文件，报 `LoaderError`。版本号字符串前缀是
     * `YmdHis`（见 `TemplatePackageService::nextVersion()`），按字典序
     * 降序排序即等价于按生成时间降序——保留的"上一个版本"就是除
     * `$keepVersion` 外字典序最大的那一个，其余更早的版本才真正删除。
     */
    private function pruneOtherVersions(string $dir, string $keepVersion, ?string $keepComposite = null): void
    {
        $packRoot = $this->packRoot($dir);
        if (!is_dir($packRoot)) {
            return;
        }

        $entries = scandir($packRoot);
        if ($entries === false) {
            return;
        }

        $candidates = [];
        $composites = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (str_ends_with($entry, '.tmp') || str_contains($entry, '.tmp-')) {
                continue;
            }
            // ：覆盖层合成目录 `{version}@{fp}` 跟着它的版本走，单独处理。
            if (str_contains($entry, '@')) {
                $composites[] = $entry;

                continue;
            }
            if ($entry !== $keepVersion) {
                $candidates[] = $entry;
            }
        }

        rsort($candidates);
        // 保留集合：刚物化的版本 + `current.json` 指向的版本（预热别的版本时它不能被裁掉）+ 按降序补足到配置份数的其余版本。
        $pinned  = [$keepVersion];
        $current = $this->registry->currentVersion($dir);
        if ($current !== null && $current !== $keepVersion) {
            $pinned[] = $current;
        }
        $others = array_values(array_filter($candidates, static fn (string $e): bool => !in_array($e, $pinned, true)));
        $keep   = array_merge($pinned, array_slice($others, 0, max(0, $this->keepVersions() - count($pinned))));

        foreach ($candidates as $entry) {
            if (in_array($entry, $keep, true)) {
                continue;
            }
            self::removeDirectory($packRoot . DIRECTORY_SEPARATOR . $entry);
        }

        // 合成目录：版本已被清理的整组删掉；保留的版本只留刚合成的那份 + 最近一份旧的（代码发布后旧指纹目录上可能还有并发
        // 渲染，同 R3），更早的删掉。
        $byVersion = [];
        foreach ($composites as $entry) {
            $byVersion[(string) strstr($entry, '@', true)][] = $entry;
        }
        foreach ($byVersion as $version => $group) {
            if (!in_array((string) $version, $keep, true)) {
                foreach ($group as $entry) {
                    self::removeDirectory($packRoot . DIRECTORY_SEPARATOR . $entry);
                }

                continue;
            }
            $composedAt = static fn (string $entry): float => (float) @file_get_contents($packRoot . DIRECTORY_SEPARATOR . $entry . DIRECTORY_SEPARATOR . self::COMPOSED_AT);
            usort($group, static fn (string $a, string $b): int => $composedAt($b) <=> $composedAt($a));
            $keptOther = false;
            foreach ($group as $entry) {
                if ($entry === $keepComposite) {
                    continue;
                }
                if (!$keptOther) {
                    $keptOther = true;

                    continue;
                }
                self::removeDirectory($packRoot . DIRECTORY_SEPARATOR . $entry);
            }
        }
    }

    /**
     * 覆盖层版本的合成目录：`theme/{dir}/` → 覆盖层文件 → 删掉 `removed`，按内建包指纹分目录。
     * 内建包已不存在（代码里删掉了这个包）时只剩覆盖层文件可用，返回 `{version}/` 本身并记日志。
     */
    private function composeOverlay(string $dir, string $version, string $raw, bool $prune): ?string
    {
        $builtinRoot = $this->app->make(TemplateListService::class)->builtinPackRoot($dir);
        if ($builtinRoot === null) {
            Log::warning("DynamicTemplatePackCache 覆盖层版本找不到内建包，只用覆盖层文件：dir={$dir}，version={$version}");

            return $raw;
        }

        $composite = $version . '@' . $this->fingerprint($builtinRoot);
        $root      = $this->packRoot($dir) . DIRECTORY_SEPARATOR . $composite;
        if (is_dir($root)) {
            $real = realpath($root);

            return $real !== false ? $real : null;
        }

        /** @var mixed $marker */
        $marker  = json_decode((string) file_get_contents($raw . DIRECTORY_SEPARATOR . self::OVERLAY_MARKER), true);
        $removed = is_array($marker) && is_array($marker['removed'] ?? null) ? $marker['removed'] : [];
        $tmpRoot = $root . '.tmp-' . bin2hex(random_bytes(6));

        try {
            foreach ([$builtinRoot, $raw] as $layer) {
                foreach (self::walkFiles($layer) as $relpath => $absolute) {
                    $target = $tmpRoot . DIRECTORY_SEPARATOR . $relpath;
                    $parent = dirname($target);
                    if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                        throw new \RuntimeException("无法创建本地缓存目录：{$parent}");
                    }
                    if (!copy($absolute, $target)) {
                        throw new \RuntimeException("无法写入本地缓存文件：{$target}");
                    }
                }
            }
            foreach ($removed as $relpath) {
                if (is_string($relpath) && TemplateFilePathGuard::isSafeRelpath($relpath)) {
                    @unlink($tmpRoot . DIRECTORY_SEPARATOR . $relpath);
                }
            }
            if (!is_dir($tmpRoot) && !mkdir($tmpRoot, 0755, true) && !is_dir($tmpRoot)) {
                throw new \RuntimeException("无法创建本地缓存目录：{$tmpRoot}");
            }
            file_put_contents($tmpRoot . DIRECTORY_SEPARATOR . self::COMPOSED_AT, sprintf('%.6F', microtime(true)));
        } catch (Throwable $e) {
            Log::warning("DynamicTemplatePackCache 合成覆盖层失败，回落调用方既有降级口径：dir={$dir}，version={$version}，" . $e->getMessage());
            self::removeDirectory($tmpRoot);

            return null;
        }

        if (!@rename($tmpRoot, $root)) {
            self::removeDirectory($tmpRoot);
        }

        if ($prune) {
            $this->pruneOtherVersions($dir, $version, $composite);
        }

        $real = realpath($root);

        return $real !== false ? $real : null;
    }

    /** 内建包文件清单（relpath、大小、修改时间）的摘要；代码发布改了任何一个文件它就变。 */
    private function fingerprint(string $builtinRoot): string
    {
        // 不做实例内缓存：常驻的容器（测试进程、将来的常驻运行时）里同一个实例会跨越一次代码发布。
        $parts = [];
        foreach (self::walkFiles($builtinRoot) as $relpath => $absolute) {
            $parts[] = $relpath . "\0" . (int) filesize($absolute) . "\0" . (int) filemtime($absolute);
        }
        sort($parts);

        return substr(sha1(implode("\n", $parts)), 0, 12);
    }

    /**
     * 目录下全部普通文件：relpath（`/` 分隔）=> 绝对路径。跳过隐藏文件（含 {@see OVERLAY_MARKER}）与解析后落在目录之外的条目
     * （同 `TemplatePackageService::walkBuiltin()` 的容器化校验）。
     *
     * @return array<string, string>
     */
    private static function walkFiles(string $root): array
    {
        $realBase = realpath($root);
        if ($realBase === false) {
            return [];
        }

        $prefix = $realBase . DIRECTORY_SEPARATOR;
        $files  = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($realBase, \FilesystemIterator::SKIP_DOTS)) as $fileInfo) {
            if (!$fileInfo instanceof \SplFileInfo || !$fileInfo->isFile()) {
                continue;
            }
            $real = realpath($fileInfo->getPathname());
            if ($real === false || !str_starts_with($real, $prefix)) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($prefix)));
            if (str_starts_with(basename($relative), '.')) {
                continue;
            }
            $files[$relative] = $real;
        }

        return $files;
    }

    /**
     * `template.cache_keep_versions`；读取失败或不是 2~20 的整数一律回落 {@see KEEP_VERSIONS}。下限 2 是 R3 的并发渲染保护
     * （当前版本 + 上一个版本），配置里写成 0 / 1 的坏值也不会把它突破。
     */
    private function keepVersions(): int
    {
        try {
            $value = $this->app->make(ConfigService::class)->get('template')['cache_keep_versions'] ?? null;
        } catch (Throwable $e) {
            Log::warning('DynamicTemplatePackCache 读取 cache_keep_versions 失败，回落默认 ' . self::KEEP_VERSIONS . '：' . $e->getMessage());

            return self::KEEP_VERSIONS;
        }

        return is_int($value) ? max(self::KEEP_VERSIONS, min(20, $value)) : self::KEEP_VERSIONS;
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
