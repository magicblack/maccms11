<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use MatthiasMullie\Minify\CSS as MinifyCss;
use MatthiasMullie\Minify\JS as MinifyJs;

/**
 * 发布产物 CSS/JS 压缩（封装 matthiasmullie/minify；fail-soft）。
 * 库缺失或单文件完整性失败时保留原文并记 skipped / error_log。
 */
final class PageBuilderAssetMinifier
{
    /** @var list<string> */
    private const JS_RESERVED = [
        'function', 'return', 'typeof', 'object', 'string', 'number', 'boolean',
        'undefined', 'null', 'true', 'false', 'window', 'document', 'length',
        'prototype', 'arguments', 'default', 'switch', 'catch', 'throw', 'while',
        'break', 'continue', 'finally', 'extends', 'import', 'export', 'class',
        'const', 'static', 'public', 'private', 'protected', 'package',
    ];

    public static function minifyCss(string $src): string
    {
        if (!self::minifyBackendAvailable()) {
            return $src;
        }
        $minifier = new MinifyCss();
        $minifier->add($src);

        return trim($minifier->minify());
    }

    public static function minifyJs(string $src): string
    {
        if (!self::minifyBackendAvailable()) {
            return $src;
        }
        // 单测钩子：模拟「压成空」以覆盖 fail-soft + skipped 路径
        if (getenv('PB_MINIFY_FORCE_EMPTY_JS') === '1') {
            return '';
        }
        $minifier = new MinifyJs();
        $minifier->add($src);

        return trim($minifier->minify());
    }

    /**
     * 就地压缩发布文件表中的 .css / .js；失败或完整性校验不过则保留原文并记 warning。
     *
     * @param array<string, string> $files
     *
     * @return array{files: array<string, string>, skipped: list<string>}
     */
    public static function minifyPublishFiles(array $files): array
    {
        if (!self::minifyBackendAvailable()) {
            error_log('[PageBuilderAssetMinifier] matthiasmullie/minify unavailable; publish assets left unminified');
            $skipped = [];
            foreach ($files as $rel => $content) {
                if ($content === '') {
                    continue;
                }
                $lower = strtolower($rel);
                if (str_ends_with($lower, '.css') || str_ends_with($lower, '.js')) {
                    $skipped[] = $rel;
                }
            }

            return ['files' => $files, 'skipped' => $skipped];
        }

        $skipped = [];
        foreach ($files as $rel => $content) {
            if ($content === '') {
                continue;
            }
            $lower = strtolower($rel);
            try {
                if (str_ends_with($lower, '.css')) {
                    $out = self::minifyCss($content);
                    // 仅注释/空白 → 压缩为空：保留原文，不算损坏
                    if ($out === '' && self::cssBodyWithoutComments($content) === '') {
                        continue;
                    }
                    if ($out === '' || !self::cssLooksIntact($content, $out)) {
                        $skipped[] = $rel;
                        error_log('[PageBuilderAssetMinifier] skip ' . $rel . ': css integrity check failed');
                        continue;
                    }
                    $files[$rel] = $out;
                } elseif (str_ends_with($lower, '.js')) {
                    $out = self::minifyJs($content);
                    if ($out === '' && self::jsBodyWithoutComments($content) === '') {
                        continue;
                    }
                    if ($out === '' || !self::jsLooksIntact($content, $out)) {
                        $skipped[] = $rel;
                        error_log('[PageBuilderAssetMinifier] skip ' . $rel . ': js integrity check failed');
                        continue;
                    }
                    $files[$rel] = $out;
                }
            } catch (\Throwable $e) {
                $skipped[] = $rel;
                error_log('[PageBuilderAssetMinifier] skip ' . $rel . ': ' . $e->getMessage());
            }
        }

        return ['files' => $files, 'skipped' => $skipped];
    }

    /**
     * 库是否可用。测试可用 PB_MINIFY_FORCE_UNAVAILABLE=1 模拟缺失。
     */
    private static function minifyBackendAvailable(): bool
    {
        if (getenv('PB_MINIFY_FORCE_UNAVAILABLE') === '1') {
            return false;
        }

        return class_exists(MinifyCss::class) && class_exists(MinifyJs::class);
    }

    /**
     * 去掉 CSS 块注释后的正文（用于「仅注释」判定与花括号计数）；保留引号内 image/*。
     */
    private static function cssBodyWithoutComments(string $src): string
    {
        return trim(self::stripCssBlockComments($src));
    }

    private static function jsBodyWithoutComments(string $src): string
    {
        return trim(self::stripCssBlockComments($src));
    }

    /**
     * 去掉 CSS 块注释，但保留引号字符串内的 `/*`（如 image/*）。
     */
    private static function stripCssBlockComments(string $src): string
    {
        $len = strlen($src);
        $out = '';
        $i   = 0;
        while ($i < $len) {
            $c = $src[$i];
            if ($c === '"' || $c === "'") {
                $quote = $c;
                $out .= $c;
                ++$i;
                while ($i < $len) {
                    $ch = $src[$i];
                    $out .= $ch;
                    if ($ch === '\\' && $i + 1 < $len) {
                        $out .= $src[$i + 1];
                        $i += 2;
                        continue;
                    }
                    ++$i;
                    if ($ch === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($c === '/' && $i + 1 < $len && $src[$i + 1] === '*') {
                $i += 2;
                while ($i + 1 < $len && !($src[$i] === '*' && $src[$i + 1] === '/')) {
                    ++$i;
                }
                $i += 2;

                continue;
            }
            $out .= $c;
            ++$i;
        }

        return $out;
    }

    /**
     * 压缩前后花括号数量须一致（在剥注释后比较，避免注释里的 {} 误杀），
     * 且不得丢掉 `[accept="image/*"]` 选择器。
     */
    private static function cssLooksIntact(string $src, string $out): bool
    {
        $srcBody = self::stripCssBlockComments($src);
        if (substr_count($srcBody, '{')    !== substr_count($out, '{')
            || substr_count($srcBody, '}') !== substr_count($out, '}')) {
            return false;
        }
        if (str_contains($srcBody, '[accept="image/*"]') && !str_contains($out, '[accept="image/*"]')) {
            return false;
        }
        if (str_contains($srcBody, "[accept='image/*']") && !str_contains($out, "[accept='image/*']")) {
            return false;
        }

        return true;
    }

    /**
     * JS 完整性：体积 + 长标识符保留。
     * 不做半解析花括号平衡（正则字面量里的 `{` 会误杀）；发布路径另有 kit 样本标识符回归单测。
     */
    private static function jsLooksIntact(string $src, string $out): bool
    {
        $srcBody = trim(self::stripCssBlockComments($src));
        if ($srcBody === '') {
            return true;
        }
        $minBytes = (int) max(16, strlen($srcBody) * 0.2);
        if (strlen($out) < $minBytes) {
            return false;
        }
        if (!(bool) preg_match('/[A-Za-z_][A-Za-z0-9_]{2,}/', $out)) {
            return false;
        }

        return self::jsKeepsIdentifiers($srcBody, $out);
    }

    /**
     * 原文中长度 ≥6 的非保留标识符，至少一半须仍出现在压缩结果里。
     */
    private static function jsKeepsIdentifiers(string $srcBody, string $out): bool
    {
        if (!preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]{5,})\b/', $srcBody, $m)) {
            return true;
        }
        $ids = [];
        foreach ($m[1] as $id) {
            if (in_array(strtolower($id), self::JS_RESERVED, true)) {
                continue;
            }
            $ids[$id] = true;
        }
        if ($ids === []) {
            return true;
        }
        $kept = 0;
        foreach (array_keys($ids) as $id) {
            if (str_contains($out, $id)) {
                ++$kept;
            }
        }
        $need = max(1, (int) ceil(count($ids) * 0.5));

        return $kept >= $need;
    }
}
