<?php

declare(strict_types=1);

namespace migration\support;

use app\common\service\template\TemplatePackageFileGuard;
use app\common\service\TemplateListService;
use app\common\util\ThemePreset;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * v10 Page Builder 主题：`template/<dir>/info.ini` 含 `pb_enabled` 为真。读法照 v10
 * `ThemePreset::readPbMeta:79` / `readIniMap:837`：逐行 `explode('=', 2)` 后 `trim`，`pb_enabled` 取 `1/true/yes/on`（不区分大小写）。
 * v10 的 `pb-sandbox` 兼容分支（目录名为 `pb-sandbox` 时视为 PB）是设计器沙盒，不是站长主题，不迁。
 *
 * `SiteConfigStep`（`template.active` 是否报跳过）与 `ThemeDesignStep`（是否重建主题包）共用这一份判定。
 */
final class V10PageBuilderTheme
{
    public const TEMPLATE_DIR = 'template';

    /** 跟着重建进 v11 包的 v10 文件：包根 `info.ini` 与 `asset/` 下的静态资源。 */
    private const ROOT_FILES = ['info.ini'];

    private function __construct()
    {
    }

    /**
     * @return string|null v10 主题是 PB 时返回 `info.ini` 里的 `pb_preset`（经 v11 `ThemePreset::normalizeId()`；没写时为空串），否则 null
     */
    public static function preset(string $root, string $dir): ?string
    {
        if (!TemplateListService::isValidName($dir)) {
            return null;
        }
        $file = $root . '/' . self::TEMPLATE_DIR . '/' . $dir . '/info.ini';
        if (is_link($file) || !is_file($file)) {
            return null;
        }

        $map = [];
        foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$k, $v]       = explode('=', $line, 2);
            $map[trim($k)] = trim($v);
        }

        if (!in_array(strtolower($map['pb_enabled'] ?? ''), ['1', 'true', 'yes', 'on'], true)) {
            return null;
        }

        $preset = $map['pb_preset'] ?? '';

        return $preset === '' ? '' : ThemePreset::normalizeId($preset);
    }

    /**
     * `theme_design` 步骤会不会重建这个主题：v10 主题是 PB，且 `theme_design/<dir>/published.json` 里有非空的 `pages`
     * （`ThemeDesignStep` 在消毒后再判一次；这里给 `SiteConfigStep` 决定 `template.active` 要不要报跳过）。
     */
    public static function willRebuild(string $root, string $dir): bool
    {
        if (self::preset($root, $dir) === null) {
            return false;
        }
        $file = $root . '/application/data/theme_design/' . $dir . '/published.json';
        if (is_link($file) || !is_file($file)) {
            return false;
        }
        /** @var mixed $raw */
        $raw = json_decode((string) file_get_contents($file), true);

        return is_array($raw) && is_array($raw['pages'] ?? null) && $raw['pages'] !== [];
    }

    /**
     * v10 主题目录里要带进 v11 包的文件：包根 `info.ini` 与 `asset/**`，逐个过模板市场整包安装的白名单
     * {@see TemplatePackageFileGuard::reject()}。符号链接不跟。
     *
     * @return array{files: array<string, string>, rejected: array<string, string>} relpath => 内容；被拒的 relpath => 原因
     */
    public static function packageFiles(string $root, string $dir): array
    {
        $base     = $root . '/' . self::TEMPLATE_DIR . '/' . $dir;
        $files    = [];
        $rejected = [];

        $candidates = [];
        foreach (self::ROOT_FILES as $name) {
            if (!is_link($base . '/' . $name) && is_file($base . '/' . $name)) {
                $candidates[$name] = $base . '/' . $name;
            }
        }
        if (!is_link($base . '/asset') && is_dir($base . '/asset')) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/asset', FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                /** @var SplFileInfo $info */
                if ($info->isLink() || !$info->isFile()) {
                    continue;
                }
                $candidates[substr($info->getPathname(), strlen($base) + 1)] = $info->getPathname();
            }
        }
        ksort($candidates, SORT_STRING);

        foreach ($candidates as $relpath => $path) {
            $content = (string) file_get_contents($path);
            $reason  = TemplatePackageFileGuard::reject((string) $relpath, $content);
            if ($reason !== null) {
                $rejected[(string) $relpath] = $reason;

                continue;
            }
            $files[(string) $relpath] = $content;
        }

        return ['files' => $files, 'rejected' => $rejected];
    }
}
