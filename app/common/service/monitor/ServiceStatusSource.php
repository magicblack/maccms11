<?php

declare(strict_types=1);

namespace app\common\service\monitor;

/**
 * MySQL 与 Valkey 的原始状态来源，可注入以便用假实现验证采样与做差，不依赖真实服务。
 * 取不到（超时、权限、连接失败）一律返回 `null`，不抛异常——失败只让对应服务的项为 `null`。
 */
interface ServiceStatusSource
{
    /**
     * `SHOW GLOBAL STATUS` 的 `Threads_connected`/`Threads_running`/`Questions`/`Slow_queries`/
     * `Innodb_buffer_pool_read_requests`/`Innodb_buffer_pool_reads`/`Uptime`，加 `SHOW GLOBAL VARIABLES` 的 `max_connections` 与 `slow_query_log`，
     * 键为变量名，值为原始字符串。
     *
     * @return array<string, string>|null
     */
    public function mysql(): ?array;

    /**
     * Valkey `INFO` 的 `used_memory`/`maxmemory`/`connected_clients`/`instantaneous_ops_per_sec`/`evicted_keys`，
     * 键为字段名，值为原始字符串。
     *
     * @return array<string, string>|null
     */
    public function valkey(): ?array;
}
