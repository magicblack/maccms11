<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\service\template\TemplatePackageService;
use app\common\util\ThemePreset;

/**
 * 将版式预设壳 CSS 等产物写入模板包（对象存储）。
 */
final class PageBuilderPresetApplier
{
    /**
     * 非可视化编排的播放器/密码门模板。旧 PB 主题可能由更早的 starter 创建，
     * 后续发布只编译可编辑路由，不会自动补这些文件；发布时按当前生效文件只补缺失项，
     * 不覆盖站长已在线编辑过的同名模板。
     */
    private const FIXED_PLAYER_TEMPLATES = [
        'html/vod/player.twig',
        'html/vod/player_pwd.twig',
        'html/vod/downer.twig',
        'html/vod/downer_pwd.twig',
    ];

    public function __construct(
        private readonly TemplatePackageService $packages,
    ) {
    }

    public function applyShellToPackage(string $dir, string $presetId): bool
    {
        $files = $this->collectPresetOverlayFiles($presetId);
        if ($files === []) {
            return false;
        }

        try {
            $this->packages->publishFiles($dir, $dir, $files);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * 以版式重置：把 v10 `_shared/starter`（+ NP2 kit starter 覆写）与本次编译产物**覆盖写**到目标包。
     *
     * 不用 `publishFromFilesystem()`（它会以 starter 为底写出**完整版本**，等于把整包换成 starter）：那样站点的
     * 广告脚本 `asset/ads/*.js`、在线编辑过的文件、站长新增的文件、`info.ini` 里的主题名全部一起消失。
     * 这里改成同名覆盖写——starter 里有的文件换成最新版本，其余文件原样留在包里（内建包上还会变成覆盖层，
     * 之后代码发布依旧生效，见 ）。
     *
     * `info.ini` 刻意不覆盖：那是站点自己的主题名/简介/作者，与版式无关。
     *
     * @param array<string, string> $pbArtifactFiles 首页编译产物、kit 组件等
     */
    public function rebasePackageToSkeleton(string $targetDir, string $presetId, array $pbArtifactFiles): void
    {
        $root = ThemePreset::sharedStarterKitRoot();
        if (!is_dir($root)) {
            throw new \RuntimeException('PB starter kit missing: ' . $root);
        }

        $files = array_merge($this->readStarterTreeFiles($root), $this->mergeStarterPublishFiles($presetId, $pbArtifactFiles));
        unset($files['info.ini']);

        if ($files === []) {
            return;
        }

        // 审核补：同名覆盖写不会删文件，换版式时上一个版式独有的 starter 文件会留在包里继续生效
        // （np2 → clean 后仍渲染 np2 的 `html/user/buy.twig`、加载 np2 脚本）。凡是「某个版式 starter 提供、
        // 本次新版式不提供」的文件一律删掉；不属于任何 starter 的文件（广告脚本、站点新增文件）不受影响。
        /** @var array<string, string|null> $changes */
        $changes = $files;
        foreach (array_keys($this->collectNp2StarterOverlayFiles()) as $rel) {
            if (!array_key_exists($rel, $changes) && $rel !== 'info.ini') {
                $changes[$rel] = null;
            }
        }

        $this->packages->publishFiles($targetDir, $targetDir, $changes);
    }

    /**
     * 发布时补齐旧包缺失的固定播放器模板。
     *
     * @param array<int, string> $existingFiles 源包当前生效文件的相对路径
     *
     * @return array<string, string>
     */
    public function missingFixedPlayerTemplates(array $existingFiles): array
    {
        $root = ThemePreset::sharedStarterKitRoot();
        if (!is_dir($root)) {
            return [];
        }

        $existing = array_fill_keys($existingFiles, true);
        $files    = [];
        foreach (self::FIXED_PLAYER_TEMPLATES as $relpath) {
            if (isset($existing[$relpath])) {
                continue;
            }
            $path = $root . '/' . $relpath;
            if (!is_file($path)) {
                continue;
            }
            $bytes = file_get_contents($path);
            if ($bytes !== false) {
                $files[$relpath] = $bytes;
            }
        }

        return $files;
    }

    /**
     * starter 目录里的全部文件（relpath => 内容），跳过 `info.ini` 与点文件。
     *
     * @return array<string, string>
     */
    private function readStarterTreeFiles(string $root): array
    {
        $out      = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $sub = substr($file->getPathname(), strlen($root) + 1);
            $sub = str_replace('\\', '/', $sub);
            if ($sub === 'info.ini' || str_starts_with(basename($sub), '.')) {
                continue;
            }
            $bytes = file_get_contents($file->getPathname());
            if ($bytes !== false) {
                $out[$sub] = $bytes;
            }
        }

        return $out;
    }

    /**
     * create-from-preset / preset_reset 写入对象存储前的覆盖层（NP2 覆写 + 壳 CSS + PB 编译产物）。
     *
     * @param array<string, string> $files
     *
     * @return array<string, string>
     */
    public function mergeStarterPublishFiles(string $presetId, array $files): array
    {
        $presetId = ThemePreset::normalizeId($presetId);
        if ($presetId === 'preset-np2') {
            $files = array_merge($this->collectNp2StarterOverlayFiles(), $files);
        }

        return array_merge($this->collectPresetOverlayFiles($presetId), $files);
    }

    /**
     * @return array<string, string>
     */
    private function collectPresetOverlayFiles(string $presetId): array
    {
        $files = [];
        $css   = ThemePreset::mergeShellCssContent(ThemePreset::normalizeId($presetId));
        if ($css !== null) {
            $files['asset/css/pb-shell.css'] = $css;
        }

        return $files;
    }

    /**
     * preset-np2：kit `preset-np2/starter` 覆写（对齐 v10 `syncNp2StarterShell`）。
     *
     * @return array<string, string>
     */
    public function collectNp2StarterOverlayFiles(): array
    {
        $root = ThemePreset::np2KitStarterDir();
        if (!is_dir($root)) {
            return [];
        }

        $out      = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $sub   = substr($file->getPathname(), strlen($root) + 1);
            $sub   = str_replace('\\', '/', $sub);
            $bytes = file_get_contents($file->getPathname());
            if ($bytes !== false) {
                $out[$sub] = $bytes;
            }
        }

        return $out;
    }
}
