<?php

declare(strict_types=1);

namespace app\common\service\monitor;

final class SystemMonitorProbeRuntime implements MonitorProbeRuntime
{
    public function loadavg(): array|false|null
    {
        return function_exists('sys_getloadavg') ? sys_getloadavg() : null;
    }

    public function fpmStatus(): array|false|null
    {
        return function_exists('fpm_get_status') ? fpm_get_status() : null;
    }

    public function opcacheStatus(): array|false|null
    {
        return function_exists('opcache_get_status') ? @opcache_get_status(false) : null;
    }
}
