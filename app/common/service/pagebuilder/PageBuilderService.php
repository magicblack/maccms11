<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\service\template\TemplatePackageService;

/**
 * Page Builder B 段编排：catalog、保存后同步 kit + 编译首页 Twig。
 */
final class PageBuilderService
{
    public function __construct(
        private readonly PageBuilderKitCatalog $catalog,
        private readonly PageBuilderHomepageSanitizer $homepage,
        private readonly PageBuilderTwigPageCompiler $compiler,
        private readonly PageBuilderKitSync $sync,
        private readonly PageBuilderPackOverlay $overlay,
        private readonly TemplatePackageService $packages,
    ) {
    }

    /**
     * @return array{version: int, items: list<array<string, mixed>>}
     */
    public function catalog(): array
    {
        return $this->catalog->build();
    }

    /**
     * 版式切换等后台步骤：全量 kit + 全部须发布路由编译进对象存储（与 {@see publish()} 同源，非前台运行时补写）。
     *
     * @param array<string, mixed> $cfg 保存后的完整草稿（调用方须已补齐须发布路由的 pages 种子）
     *
     * @return array<string, mixed>
     */
    public function applyAfterDraftSave(string $dir, array $cfg): array
    {
        $files = $this->publishArtifacts($dir, $cfg);
        if ($files === []) {
            return $cfg;
        }

        try {
            $this->packages->publishFiles($dir, $dir, $files);
        } catch (\Throwable) {
            // 内建只读主题：保留草稿 JSON
        }

        return $cfg;
    }

    /**
     * 预览渲染前把草稿 page 树编译进物化目录的 overlay 子目录（不覆盖已发布 twig）。
     *
     * @param array<string, mixed> $cfg
     *
     * @return bool 是否写入了 PB 产物
     */
    public function writePreviewOverlay(string $packName, array $cfg, string $packRoot, string $compileRoute = 'index/index'): bool
    {
        $files = $this->overlay->buildArtifactFiles(
            $packName,
            $cfg,
            $this->homepage,
            $this->sync,
            $this->compiler,
            true,
            $packRoot,
            $compileRoute,
        );
        if ($files === []) {
            return false;
        }

        $overlayRoot = rtrim($packRoot, '/\\') . '/' . PageBuilderPackOverlay::PREVIEW_OVERLAY_SUBDIR;
        $this->overlay->writeFiles($overlayRoot, $files);

        return true;
    }

    /**
     * @param array<string, mixed> $cfg
     *
     * @return array<string, string> relpath => content for publishFiles
     */
    public function publishArtifacts(string $dir, array $cfg): array
    {
        return $this->overlay->buildPublishArtifactFiles(
            $dir,
            $cfg,
            $this->homepage,
            $this->sync,
            $this->compiler,
            $this->packages,
        );
    }
}
