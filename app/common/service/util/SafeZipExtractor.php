<?php

declare(strict_types=1);

namespace app\common\service\util;

use app\common\service\plugin\market\PluginFilePathGuard;
use RuntimeException;
use ZipArchive;

final class SafeZipExtractor
{
    public const MAX_ENTRIES     = 5000;
    public const MAX_TOTAL_BYTES = 52428800;
    public const MAX_FILE_BYTES  = 10240000;

    /** @return array{root: string, cleanup: string, files: array<int, string>} */
    public function extract(string $archive, string $temporaryRoot): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('zip 扩展不可用');
        }
        if (!is_dir($temporaryRoot) && !mkdir($temporaryRoot, 0700, true) && !is_dir($temporaryRoot)) {
            throw new RuntimeException('无法创建临时目录');
        }
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new RuntimeException('插件包不是合法 zip');
        }
        $root = $temporaryRoot . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        if (!mkdir($root, 0700, true)) {
            $zip->close();
            throw new RuntimeException('无法创建解压目录');
        }
        $files   = [];
        $entries = [];
        $total   = 0;
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new RuntimeException('zip 条目数超过限制');
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat     = $zip->statIndex($index);
                $name     = is_array($stat) ? (string) $stat['name'] : '';
                $relative = $this->normalize($name);
                if ($relative === null || !PluginFilePathGuard::isSafeRelpath($relative)) {
                    throw new RuntimeException('zip 条目路径不安全');
                }
                if (isset($entries[$relative])) {
                    throw new RuntimeException('zip 条目路径重复');
                }
                $isDirectory        = str_ends_with($name, '/');
                $entries[$relative] = $isDirectory;
                $mode               = 0;
                $attributes         = 0;
                $attributeVersion   = 0;
                if ($zip->getExternalAttributesIndex($index, $attributeVersion, $attributes)) {
                    $mode = $attributes >> 16;
                }
                if (($mode & 0170000) === 0120000) {
                    throw new RuntimeException('zip 不允许符号链接');
                }
                if ($isDirectory) {
                    continue;
                }
                $stream = $zip->getStream($name);
                if (!is_resource($stream)) {
                    throw new RuntimeException('无法读取 zip 条目');
                }
                $target = $root . DIRECTORY_SEPARATOR . $relative;
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                    fclose($stream);
                    throw new RuntimeException('无法创建解压目录');
                }
                $output = fopen($target, 'xb');
                if (!is_resource($output)) {
                    fclose($stream);
                    throw new RuntimeException('无法写入解压文件');
                }
                $size = 0;
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 8192);
                        if ($chunk === false) {
                            throw new RuntimeException('读取 zip 条目失败');
                        }
                        if ($chunk === '') {
                            if (!feof($stream)) {
                                throw new RuntimeException('读取 zip 条目无进展');
                            }
                            continue;
                        }
                        $size  += strlen($chunk);
                        $total += strlen($chunk);
                        if ($size > self::MAX_FILE_BYTES || $total > self::MAX_TOTAL_BYTES) {
                            throw new RuntimeException('zip 解压体积超过限制');
                        }
                        $offset = 0;
                        $length = strlen($chunk);
                        while ($offset < $length) {
                            $written = fwrite($output, substr($chunk, $offset));
                            if ($written === false || $written === 0) {
                                throw new RuntimeException('写入解压文件失败');
                            }
                            $offset += $written;
                        }
                    }
                } finally {
                    fclose($stream);
                    fclose($output);
                }
                $files[] = $relative;
            }
            $realRoot = realpath($root);
            if ($realRoot === false) {
                throw new RuntimeException('解压目录无效');
            }
            foreach ($files as $relative) {
                $real = realpath($realRoot . DIRECTORY_SEPARATOR . $relative);
                if ($real === false || !str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
                    throw new RuntimeException('解压文件越过临时目录');
                }
            }
            $top        = array_values(array_unique(array_map(static fn (string $path): string => explode('/', $path)[0], array_keys($entries))));
            $actualRoot = $realRoot;
            if (!in_array('manifest.json', $files, true) && count($top) === 1) {
                $candidate = $realRoot . DIRECTORY_SEPARATOR . $top[0];
                if (is_dir($candidate)) {
                    $actualRoot = $candidate;
                    $files      = array_map(static fn (string $path): string => substr($path, strlen($top[0]) + 1), $files);
                }
            }
            return ['root' => $actualRoot, 'cleanup' => $realRoot, 'files' => $files];
        } catch (\Throwable $exception) {
            $this->remove($root);
            throw $exception;
        } finally {
            $zip->close();
        }
    }

    private function normalize(string $name): ?string
    {
        if ($name === '' || str_contains($name, "\0") || str_contains(strtolower($name), '%00') || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('~^[A-Za-z]:~', $name) === 1) {
            return null;
        }
        $parts = explode('/', trim($name, '/'));
        $clean = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            $clean[] = $part;
        }
        return $clean === [] ? null : implode('/', $clean);
    }

    public function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->remove($path . DIRECTORY_SEPARATOR . $item);
        }
        @rmdir($path);
    }
}
