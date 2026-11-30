<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

use app\common\service\template\TemplateFilePathGuard;
use app\common\service\template\TemplatePackageFileGuard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 整个 v10 模板目录 → v11 模板包。
 *
 * 输入只读。输出布局：`info.ini`（追加 `engine = twig`、`compat = v10`）、`html/**` 逐个转换成 `.twig`、v10 `asset/**` 原样复制、
 * 包根其它静态目录（`images/` 等）移到 `asset/<目录>/`。每个要写出的文件先过
 * {@see TemplatePackageFileGuard::reject()}，过不了的不写、列入报告——所以输出目录整体一定能通过 `rejectPackage()`。
 */
final class V10PackConverter
{
    /** 包根直接保留的文件（与 `TemplatePackageFileGuard::ROOT_FILES` 一致，`info.ini` 另行生成）。 */
    private const ROOT_FILES = ['config.defaults.json', 'config.defaults.json.example'];

    /**
     * @return ConvertReport
     */
    public function convert(string $src, string $dst): ConvertReport
    {
        $src = rtrim($src, '/');
        $dst = rtrim($dst, '/');
        if (!is_dir($src . '/html')) {
            throw new RuntimeException('输入目录下没有 html/：' . $src);
        }
        if (is_dir($dst) && (scandir($dst) ?: []) !== ['.', '..']) {
            throw new RuntimeException('输出目录已存在且不为空，不覆盖：' . $dst);
        }

        $report  = new ConvertReport();
        $htmlDir = $src . '/html';
        $loader  = static function (string $name) use ($htmlDir): ?string {
            if (!TemplateFilePathGuard::isSafeRelpath('html/' . $name . '.html')) {
                return null;
            }
            $path = $htmlDir . '/' . $name . '.html';

            return is_file($path) ? (string) file_get_contents($path) : null;
        };
        $converter = new V10TemplateConverter($loader);

        $this->write($dst, 'info.ini', $this->infoIni($src), $report);

        foreach (self::files($src) as $rel) {
            $abs = $src . '/' . $rel;
            if (str_starts_with($rel, 'html/')) {
                if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) !== 'html') {
                    $this->copyStatic($dst, 'asset/' . $rel, $abs, $rel, $report);
                    continue;
                }
                $twig = $converter->convert((string) file_get_contents($abs), substr($rel, 5), $report);
                $this->write($dst, substr($rel, 0, -5) . '.twig', $twig, $report);
                continue;
            }
            if (!str_contains($rel, '/')) {
                if ($rel === 'info.ini') {
                    continue;
                }
                if (in_array($rel, self::ROOT_FILES, true)) {
                    $this->write($dst, $rel, (string) file_get_contents($abs), $report);
                    continue;
                }
                $report->packNote('包根文件 `' . $rel . '` 不是 v11 模板包允许的文件，已跳过');
                continue;
            }
            $target = str_starts_with($rel, 'asset/') ? $rel : 'asset/' . $rel;
            $this->copyStatic($dst, $target, $abs, $rel, $report);
        }

        $moved = [];
        foreach (scandir($src) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && $entry !== 'html' && $entry !== 'asset' && is_dir($src . '/' . $entry)) {
                $moved[] = $entry . '/';
            }
        }
        if ($moved !== []) {
            $report->packNote('包根静态目录 ' . implode('、', array_map(static fn (string $d): string => '`' . $d . '`', $moved)) . ' 已移到 `asset/` 下，模板里 `{$maccms.path_tpl}…` 的引用已改成 `asset(…)`');
        }

        return $report;
    }

    private function copyStatic(string $dst, string $target, string $abs, string $rel, ConvertReport $report): void
    {
        $content = (string) file_get_contents($abs);
        $reason  = TemplatePackageFileGuard::reject($target, $content);
        if ($reason !== null) {
            $report->packNote('`' . $rel . '` 不能放进 v11 模板包（' . $reason . '），已跳过');

            return;
        }
        $this->write($dst, $target, $content, $report);
    }

    private function write(string $dst, string $rel, string $content, ConvertReport $report): void
    {
        $reason = TemplatePackageFileGuard::reject($rel, $content);
        if ($reason !== null) {
            $report->packNote('`' . $rel . '` 不能放进 v11 模板包（' . $reason . '），已跳过');

            return;
        }
        $path = $dst . '/' . $rel;
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建目录：' . $dir);
        }
        file_put_contents($path, $content);
    }

    private function infoIni(string $src): string
    {
        $info = is_file($src . '/info.ini') ? (parse_ini_file($src . '/info.ini', false, INI_SCANNER_RAW) ?: []) : [];
        $out  = '';
        foreach (['name', 'lastdate', 'version', 'author', 'intro'] as $key) {
            if (isset($info[$key]) && is_string($info[$key]) && $info[$key] !== '') {
                $out .= $key . ' = ' . self::iniValue($info[$key]) . "\n";
            }
        }

        return $out . "engine = twig\ncompat = v10\n";
    }

    private static function iniValue(string $value): string
    {
        $value = str_replace(["\r", "\n", '"'], [' ', ' ', "'"], trim($value));

        return '"' . $value . '"';
    }

    /**
     * 包内全部文件的相对路径（排序后返回，输出与报告稳定）；符号链接与隐藏文件跳过。
     *
     * @return list<string>
     */
    private static function files(string $root): array
    {
        $out = [];
        $it  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (preg_match('#(^|/)\.#', $rel) === 1) {
                continue;
            }
            $out[] = $rel;
        }
        sort($out);

        return $out;
    }
}
