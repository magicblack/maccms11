<?php

declare(strict_types=1);

namespace app\common\service\monitor;

/**
 * v10 监控采集用到的进程级函数，抽成接口便于测试注入。`null` 表示函数不存在（CLI、FrankenPHP 下没有
 * `fpm_get_status()` 是常态），`false` 表示函数存在但调用失败。
 */
interface MonitorProbeRuntime
{
    /** @return array<int, float>|false|null `sys_getloadavg()` */
    public function loadavg(): array|false|null;

    /** @return array<string, mixed>|false|null `fpm_get_status()` */
    public function fpmStatus(): array|false|null;

    /** @return array<string, mixed>|false|null `opcache_get_status(false)` */
    public function opcacheStatus(): array|false|null;
}
