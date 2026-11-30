<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * mysqlnd 读超时按运行入口取值。
 *
 * - Web 请求（`fpm-fcgi`、`frankenphp`、`cli-server` 等）：{@see self::WEB_SECONDS} 秒。MySQL 挂起时请求在个位数秒内失败，不把 worker 池占满。
 * - 命令行（`cli`、`phpdbg`：`php think` 的 scheduler、queue 消费者、迁移、补算，以及测试进程）：不改写，沿用 php.ini（mysqlnd 默认 86400 秒）。
 *   CLI 上合法的长查询没有可靠上界（给千万行的表加索引、按天汇总上千万行明细），固定值一旦切断，迁移会停在一半、汇总会缺天；
 *   Web 侧收紧的理由在 CLI 不成立：queue 消费者有进程级 `--timeout`，scheduler 逐条任务隔离失败。
 *
 * 必须在 `new PDO()` 之前生效（mysqlnd 在建连那一刻读取该值），所以由 `config/database.php` 调用。
 */
final class MysqlReadTimeout
{
    public const WEB_SECONDS = 8;

    private const CLI_SAPIS = ['cli', 'phpdbg'];

    private function __construct()
    {
    }

    /** 该 SAPI 下要写入 `mysqlnd.net_read_timeout` 的秒数；null 表示不改写。 */
    public static function forSapi(string $sapi): ?int
    {
        return in_array($sapi, self::CLI_SAPIS, true) ? null : self::WEB_SECONDS;
    }
}
