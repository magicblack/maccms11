<?php

declare(strict_types=1);

namespace app\common\service\update;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * 制品解包防线（协议 §11.1、§15 验收第 5 条，）。
 *
 * `release-bundle` 是 tar；解包**之前**先列条目并拒绝：绝对路径、`..`、符号/硬链接、
 * 设备/管道、重复条目、条目数或声明总字节超限；解包后再扫一遍实际文件数/字节数。
 * 只用系统 `tar`，固定 `--no-same-owner --no-same-permissions`，不执行制品里的任何内容。
 */
final class ArtifactExtractor
{
    public const MAX_ENTRIES = 100000;
    public const MAX_BYTES   = 2 * 1024 * 1024 * 1024;

    /**
     * @throws UpdateVerificationException
     */
    public function extract(string $archive, string $destination, int $maxEntries = self::MAX_ENTRIES, int $maxBytes = self::MAX_BYTES): void
    {
        if (!is_file($archive) || !is_readable($archive)) {
            throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'archive unreadable');
        }
        if (file_exists($destination) && (!is_dir($destination) || (scandir($destination) ?: []) !== ['.', '..'])) {
            throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'destination not empty');
        }
        if (!is_dir($destination) && !mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'destination mkdir');
        }

        $compression = $this->compressionOption($archive);
        $names       = $this->list($archive, $compression, false);
        $verbose     = $this->list($archive, $compression, true);
        if (count($names) !== count($verbose) || $names === []) {
            $this->fail($destination, 'entry list');
        }
        if (count($names) > $maxEntries) {
            $this->fail($destination, 'entry count');
        }

        $totalBytes = 0;
        $seen       = [];
        foreach ($verbose as $index => $line) {
            $name = $names[$index];
            if (!$this->safeName($name) || isset($seen[$name])) {
                $this->fail($destination, 'entry name');
            }
            $seen[$name] = true;
            $type        = $line[0] ?? '';
            if (!in_array($type, ['-', 'd'], true)) {
                $this->fail($destination, 'entry type');
            }
            $totalBytes += $this->declaredSize($line);
            if ($totalBytes > $maxBytes) {
                $this->fail($destination, 'declared size');
            }
        }

        $command = ['tar', '--no-same-owner', '--no-same-permissions', '-x', '-f', $archive, '-C', $destination];
        if ($compression !== null) {
            $command[] = $compression;
        }
        $this->run($command);

        $actualBytes = 0;
        $actualCount = 0;
        $iterator    = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($destination, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || $file->isLink() || !$file->isFile()) {
                $this->fail($destination, 'extracted type');
            }
            $actualCount++;
            $actualBytes += max(0, (int) $file->getSize());
            if ($actualCount > $maxEntries || $actualBytes > $maxBytes) {
                $this->fail($destination, 'extracted size');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function list(string $archive, ?string $compression, bool $verbose): array
    {
        $command = ['tar', '-t', '-f', $archive];
        if ($verbose) {
            $command[] = '-v';
        }
        if ($compression !== null) {
            $command[] = $compression;
        }
        $lines = $this->run($command);
        $lines = array_values(array_filter(explode("\n", $lines), static fn (string $line): bool => $line !== ''));
        if ($verbose) {
            foreach ($lines as $line) {
                if (!preg_match('/\A[-dlbcp][rwxsStT-]{9}[.+@]?\s+\S+\s+\d+\s+\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\s/', $line)) {
                    $this->fail('', 'verbose format');
                }
            }
        }

        return $lines;
    }

    private function declaredSize(string $verboseLine): int
    {
        $fields = preg_split('/\s+/', $verboseLine);
        if (!is_array($fields) || !isset($fields[2])) {
            return 0;
        }

        return ctype_digit($fields[2]) ? (int) $fields[2] : 0;
    }

    private function safeName(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#\A[A-Za-z]:[\\\\/]#', $name) === 1) {
            return false;
        }
        $parts = preg_split('#[\\\\/]#', $name);

        return is_array($parts) && !in_array('..', $parts, true);
    }

    private function compressionOption(string $archive): ?string
    {
        if (str_ends_with($archive, '.tar.zst')) {
            $which = $this->run(['sh', '-c', 'command -v zstd || true']);
            if (trim($which) === '') {
                throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'zstd unavailable');
            }

            return '--zstd';
        }
        if (str_ends_with($archive, '.tar.gz') || str_ends_with($archive, '.tgz')) {
            return '-z';
        }
        if (str_ends_with($archive, '.tar')) {
            return null;
        }

        throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'archive format');
    }

    /**
     * @param list<string> $command
     */
    private function run(array $command): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'LC_ALL' => 'C',
            'PATH'   => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ]);
        if (!is_resource($process)) {
            throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'tar start');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'tar failed: ' . mb_substr(trim($stderr), 0, 200));
        }

        return $stdout;
    }

    private function fail(string $destination, string $reason): never
    {
        if ($destination !== '' && is_dir($destination)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($destination, \FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo) {
                    continue;
                }
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($destination);
        }
        throw new UpdateVerificationException(UpdateErrorCode::INSTALL_FAILED, 'archive rejected: ' . $reason);
    }
}
