<?php

declare(strict_types=1);

namespace app\common\service\monitor;

final class SystemResourceRuntime implements ResourceRuntime
{
    public function osFamily(): string
    {
        return PHP_OS_FAMILY;
    }

    public function role(): string
    {
        $role = env('node_role', 'web');

        return in_array($role, ['web', 'queue', 'scheduler'], true) ? $role : 'web';
    }

    public function runtimePath(): string
    {
        return app()->getRuntimePath();
    }

    public function temporaryPath(): string
    {
        return sys_get_temp_dir();
    }

    public function diskTotal(string $path): float|false
    {
        return @disk_total_space($path);
    }

    public function diskFree(string $path): float|false
    {
        return @disk_free_space($path);
    }

    public function memory(): int
    {
        return memory_get_usage(true);
    }

    public function peakMemory(): int
    {
        return memory_get_peak_usage(true);
    }

    public function opcache(): array|false
    {
        return function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    }
}
