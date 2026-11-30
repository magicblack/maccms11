<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

final class PluginPackageFileGuard
{
    private const EXTENSIONS = ['php', 'json', 'md', 'png', 'jpg', 'jpeg', 'svg'];
    private const BLOCKED    = ['.htaccess', '.htpasswd', '.user.ini', 'web.config', '.env', 'info.ini', 'install.sql'];

    public static function validate(string $relativePath, string $absolutePath): ?string
    {
        if (!PluginFilePathGuard::isSafeRelpath($relativePath) || preg_match('/^[A-Za-z]:/', $relativePath) === 1 || str_contains(strtolower($relativePath), '%00')) {
            return '文件路径不安全';
        }
        foreach (explode('/', $relativePath) as $segment) {
            if (str_starts_with($segment, '.')) {
                return '文件名被禁止';
            }
        }
        $base = basename($relativePath);
        if (in_array(strtolower($base), ['info.ini', 'install.sql'], true)) {
            return 'v10 插件包格式不受支持';
        }
        if (in_array(strtolower($base), self::BLOCKED, true)) {
            return '文件名被禁止';
        }
        $lower = strtolower($base);
        if (str_contains($lower, '.php.')) {
            return '双扩展名或危险扩展名';
        }
        $extension = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            return '文件扩展名不在白名单';
        }
        if ($extension === 'svg' && $absolutePath !== '') {
            $content = file_get_contents($absolutePath);
            if ($content === false) {
                return '无法读取 SVG 文件';
            }
            if (preg_match('/<script|onload\s*=|javascript\s*:/i', $content) === 1) {
                return 'SVG 含危险脚本';
            }
        }
        return null;
    }
}
