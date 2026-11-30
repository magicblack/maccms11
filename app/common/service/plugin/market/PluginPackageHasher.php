<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

final class PluginPackageHasher
{
    /** @param array<string, array{hash: string, size: int}> $files */
    public function hash(array $files): string
    {
        uksort($files, static fn (string $left, string $right): int => strcmp($left, $right));
        $canonical = '';
        foreach ($files as $path => $meta) {
            $digest = strtolower((string) $meta['hash']);
            $digest = str_starts_with($digest, 'sha256:') ? substr($digest, 7) : $digest;
            $canonical .= $path . "\n" . $digest . "\n" . (string) $meta['size'] . "\n";
        }

        return 'sha256:' . hash('sha256', $canonical);
    }
}
