<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use RuntimeException;
use ZipArchive;

final class PluginArchiveValidator
{
    public function __construct(private readonly PluginPackageHasher $hasher)
    {
    }

    /** @return array{manifest: array<string, mixed>, files: array<string, string>} */
    public function validate(string $archivePath, string $slug): array
    {
        $archive = new ZipArchive();
        if ($archive->open($archivePath) !== true) {
            throw new RuntimeException('Invalid archive');
        }
        try {
            if ($archive->numFiles > 5000) {
                throw new RuntimeException('Too many entries');
            }
            $files      = [];
            $totalBytes = 0;
            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $name = $archive->getNameIndex($index);
                if ($name === false || !PluginFilePathGuard::isSafeRelpath(rtrim($name, '/'))) {
                    throw new RuntimeException('Unsafe archive path');
                }
                $operatingSystem = 0;
                $attributes      = 0;
                if (!$archive->getExternalAttributesIndex($index, $operatingSystem, $attributes)
                    || (($attributes >> 16) & 0170000) === 0120000) {
                    throw new RuntimeException('Unsafe archive attributes');
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (array_key_exists($name, $files)) {
                    throw new RuntimeException('Duplicate archive path');
                }
                $stream = $archive->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('Unreadable archive entry');
                }
                $content = '';
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false) {
                            throw new RuntimeException('Unreadable archive entry');
                        }
                        $totalBytes += strlen($chunk);
                        $content .= $chunk;
                        if (strlen($content) > 10240000 || $totalBytes > 52428800) {
                            throw new RuntimeException('Archive size limit exceeded');
                        }
                    }
                } finally {
                    fclose($stream);
                }
                $files[$name] = $content;
            }
            if (!isset($files['manifest.json'])) {
                $roots = array_unique(array_map(static fn (string $name): string => explode('/', $name)[0], array_keys($files)));
                if (count($roots) !== 1) {
                    throw new RuntimeException('Missing manifest');
                }
                $prefix     = $roots[0] . '/';
                $normalized = [];
                foreach ($files as $name => $content) {
                    if (!str_starts_with($name, $prefix)) {
                        throw new RuntimeException('Invalid archive root');
                    }
                    $normalized[substr($name, strlen($prefix))] = $content;
                }
                $files = $normalized;
            }
            $manifest = json_decode($files['manifest.json'] ?? '', true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || PluginManifestValidator::validate($manifest) !== [] || $manifest['slug'] !== $slug) {
                throw new RuntimeException('Invalid manifest');
            }
            unset($files['manifest.json']);
            /** @var array<string, array{hash: string, size: int}> $declared */
            $declared = $manifest['files'];
            if (array_diff_key($files, $declared) !== [] || array_diff_key($declared, $files) !== []) {
                throw new RuntimeException('Archive file list mismatch');
            }
            foreach ($files as $name => $content) {
                $this->validateFile($name, $content);
                if (!hash_equals(substr($declared[$name]['hash'], 7), hash('sha256', $content)) || strlen($content) !== $declared[$name]['size']) {
                    throw new RuntimeException('Archive content mismatch');
                }
            }
            if (!hash_equals($this->hasher->hash($declared), (string) $manifest['package_hash'])) {
                throw new RuntimeException('Package fingerprint mismatch');
            }

            return ['manifest' => $manifest, 'files' => $files];
        } finally {
            $archive->close();
        }
    }

    private function validateFile(string $name, string $content): void
    {
        foreach (explode('/', $name) as $segment) {
            if (str_starts_with($segment, '.') || in_array(strtolower($segment), ['web.config', 'info.ini', 'install.sql'], true)) {
                throw new RuntimeException('Forbidden archive file');
            }
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, ['php', 'json', 'md', 'png', 'jpg', 'jpeg', 'svg'], true) || str_contains(strtolower($name), '.php.')) {
            throw new RuntimeException('Forbidden file extension');
        }
        if ($extension === 'svg' && preg_match('/<script|on\w+\s*=|javascript:/i', $content) === 1) {
            throw new RuntimeException('Unsafe SVG');
        }
        if ($extension !== 'php') {
            return;
        }
        $tokens = token_get_all($content);
        foreach ($tokens as $index => $token) {
            if ($token === '`' || (is_array($token) && $token[0] === T_EVAL)) {
                throw new RuntimeException('Unsafe PHP');
            }
            if (!is_array($token)) {
                continue;
            }
            $functionName = strtolower(ltrim($token[1], '\\'));
            if (in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE], true)
                && in_array($functionName, ['assert', 'shell_exec', 'exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'create_function', 'unserialize'], true)) {
                throw new RuntimeException('Unsafe PHP call');
            }
            $next = $index + 1;
            while (isset($tokens[$next]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                ++$next;
            }
            if ($token[0] === T_VARIABLE && ($tokens[$next] ?? null) === '(') {
                throw new RuntimeException('Dynamic PHP call');
            }
            if (in_array($token[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)
                && (!isset($tokens[$next]) || !is_array($tokens[$next]) || $tokens[$next][0] !== T_CONSTANT_ENCAPSED_STRING)) {
                throw new RuntimeException('Dynamic PHP include');
            }
        }
    }
}
