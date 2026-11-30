<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\pagebuilder\PageBuilderPackOverlay;
use app\common\service\template\DynamicTemplatePackCache;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplateFilePathGuard;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\TemplateListService;
use app\common\service\themedesign\ThemePreviewService;
use think\facade\Filesystem;
use think\Response;
use Throwable;

/**
 * 主题设计预览态：从本地物化目录提供 PB 组件等包根静态文件（草稿可能尚未发布到对象存储）。
 */
final class ThemePackAsset extends BaseController
{
    public function __construct(
        \think\App $app,
        private readonly ThemePreviewService $previewService,
        private readonly TemplateListService $templateListService,
        private readonly DynamicTemplatePackCache $packCache,
        private readonly DynamicTemplatePackRegistry $packRegistry,
    ) {
        parent::__construct($app);
    }

    public function serve(string $dir, string $relpath): Response
    {
        /** @var \app\Request $request */
        $request = $this->request;
        $theme   = $request->themeDesignPreview;
        $token   = $request->themeDesignPreviewToken;
        if (!is_string($theme) || $theme === '') {
            $theme = $request->get('td_theme');
            if (!is_string($theme) || $theme === '') {
                $theme = $request->cookie('td_theme');
            }
        }
        if (!is_string($token) || $token === '') {
            $token = $request->get('td_pt');
            if (!is_string($token) || $token === '') {
                $token = $request->cookie('td_pt');
            }
        }

        if (!is_string($theme) || !is_string($token) || $token === '') {
            return response('', 404);
        }
        if ($theme !== $dir || !TemplateListService::isValidName($dir) || !$this->templateListService->exists($dir)) {
            return response('', 404);
        }
        if (!$this->previewService->verify($token, $dir)) {
            return response('', 404);
        }

        $relpath = str_replace('\\', '/', $relpath);
        if (!TemplateFilePathGuard::isSafeRelpath($relpath) || !$this->isAllowedRelpath($relpath)) {
            return response('', 404);
        }

        $root = $this->packCache->materialize($dir);
        if ($root === null) {
            return response('', 404);
        }

        $overlayFile = $root . '/' . PageBuilderPackOverlay::PREVIEW_OVERLAY_SUBDIR . '/' . $relpath;
        $file        = is_file($overlayFile) ? $overlayFile : $root . '/' . $relpath;
        if (!is_file($file)) {
            $fromS3 = $this->readPackAssetFromObjectStorage($dir, $relpath);
            if ($fromS3 !== null) {
                return response($fromS3, 200, [
                    'Content-Type'  => $this->guessMime($relpath),
                    'Cache-Control' => 'no-store',
                ]);
            }

            return response('', 404);
        }

        $real     = realpath($file);
        $realRoot = realpath($root);
        if ($real === false || $realRoot === false || !str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            return response('', 404);
        }

        $mime = $this->guessMime($relpath);

        return response((string) file_get_contents($real), 200, [
            'Content-Type'  => $mime,
            'Cache-Control' => 'no-store',
        ]);
    }

    private function isAllowedRelpath(string $relpath): bool
    {
        if (str_starts_with($relpath, 'page-builder-components/')) {
            return true;
        }
        if (str_starts_with($relpath, 'asset/')) {
            return true;
        }

        return false;
    }

    private function readPackAssetFromObjectStorage(string $dir, string $relpath): ?string
    {
        if (!$this->packRegistry->exists($dir)) {
            return null;
        }
        $version = $this->packRegistry->currentVersion($dir);
        if ($version === null) {
            return null;
        }

        try {
            return (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $version, $relpath));
        } catch (Throwable) {
            return null;
        }
    }

    private function guessMime(string $relpath): string
    {
        if (str_ends_with($relpath, '.css')) {
            return 'text/css; charset=utf-8';
        }
        if (str_ends_with($relpath, '.js')) {
            return 'application/javascript; charset=utf-8';
        }
        if (str_ends_with($relpath, '.svg')) {
            return 'image/svg+xml';
        }
        if (str_ends_with($relpath, '.png')) {
            return 'image/png';
        }
        if (str_ends_with($relpath, '.woff2')) {
            return 'font/woff2';
        }

        return 'application/octet-stream';
    }
}
