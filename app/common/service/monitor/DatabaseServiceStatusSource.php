<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\cache\RawRedis;
use Redis;
use think\Cache;
use think\db\PDOConnection;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 真实的 MySQL/Valkey 状态读取。超时沿用现有上限（MySQL 读超时 8 秒见 `config/database.php`，
 * Valkey 单条命令读超时 3 秒见 `TimeoutAwareRedis`），不新增更长值；任何失败只记 warning、返回 `null`。
 */
final class DatabaseServiceStatusSource implements ServiceStatusSource
{
    private const MYSQL_STATUS = [
        'Threads_connected', 'Threads_running', 'Questions', 'Slow_queries',
        'Innodb_buffer_pool_read_requests', 'Innodb_buffer_pool_reads', 'Uptime',
    ];

    private const VALKEY_FIELDS = ['used_memory', 'maxmemory', 'connected_clients', 'instantaneous_ops_per_sec', 'evicted_keys'];

    public function __construct(private readonly Cache $cache)
    {
    }

    public function mysql(): ?array
    {
        try {
            $quoted = implode(',', array_map(static fn (string $name): string => "'" . $name . "'", self::MYSQL_STATUS));
            /** @var PDOConnection $connection */
            $connection = Db::connect();
            /** @var array<int, array<string, mixed>> $status */
            $status = $connection->query('SHOW GLOBAL STATUS WHERE Variable_name IN (' . $quoted . ')');
            /** @var array<int, array<string, mixed>> $variables */
            $variables = $connection->query("SHOW GLOBAL VARIABLES WHERE Variable_name IN ('max_connections', 'slow_query_log')");
        } catch (Throwable $e) {
            Log::warning('资源采样：读取 MySQL 状态失败：' . $e->getMessage());

            return null;
        }
        $result = [];
        foreach (array_merge($status, $variables) as $row) {
            if (isset($row['Variable_name'], $row['Value']) && is_scalar($row['Value'])) {
                $result[(string) $row['Variable_name']] = (string) $row['Value'];
            }
        }

        return $result;
    }

    public function valkey(): ?array
    {
        try {
            /** @var array<string, mixed>|false $info */
            $info = RawRedis::run($this->cache->store('redis'), static fn (Redis $redis): mixed => $redis->info());
        } catch (Throwable $e) {
            Log::warning('资源采样：读取 Valkey INFO 失败：' . $e->getMessage());

            return null;
        }
        if (!is_array($info)) {
            return null;
        }
        $result = [];
        foreach (self::VALKEY_FIELDS as $field) {
            if (isset($info[$field]) && is_scalar($info[$field])) {
                $result[$field] = (string) $info[$field];
            }
        }

        return $result;
    }
}
