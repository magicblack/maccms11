<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * v11 Page Builder kit 源码路径（唯一真相：仓库根 `page-builder-kit/`，不在 `theme/` 下）。
 */
final class PageBuilderKitPaths
{
    public static function kitRoot(): string
    {
        $configured = (string) config('page_builder.kit_path', '');
        if ($configured !== '') {
            return rtrim($configured, '/\\');
        }

        $repoKit = rtrim(root_path(), '/\\') . DIRECTORY_SEPARATOR . 'page-builder-kit';
        if (is_dir($repoKit)) {
            return $repoKit;
        }

        // 旧布局兼容（迁移前仍放在 theme/_kit）
        $legacy = rtrim(root_path(), '/\\') . DIRECTORY_SEPARATOR . 'theme' . DIRECTORY_SEPARATOR . '_kit';
        if (is_dir($legacy)) {
            return $legacy;
        }

        return $repoKit;
    }

    public static function componentsRoot(): string
    {
        return self::kitRoot() . '/components';
    }

    public static function manifestFile(): string
    {
        return self::kitRoot() . '/manifest.json';
    }

    public static function themeComponentsRel(): string
    {
        return 'page-builder-components';
    }
}
