<?php

declare(strict_types=1);

namespace app\common\util;

use think\facade\Config;

/**
 * MySQL 一主多从的**读一致性**策略。
 *
 * 产品口径（作者 2026-11-12 确认）：
 * 1. 公开页可接受短时间脏读，不做跨请求强制读主；
 * 2. 从库读出的结果**不允许**长期缓存，TTL 上限 **11 分钟（660 秒）**。
 *
 * 代码侧不判断"这次读到底打主还是从"（ThinkORM 选路在连接层，应用层拿不到
 * 一个可靠的标记）；采用更保守、可验证的口径：**只要开启了读写分离，所有
 * 内容/页面缓存写入的 TTL 都硬钳到 660 秒**。这样即使某次读打到了落后从库，
 * 脏数据最多存活 11 分钟，不会因为 1 小时/1 天的 TTL 被放大。
 *
 * `rw_separate=false`（默认/回滚后）时原样返回，不改任何既有 TTL。
 */
final class ReadWritePolicy
{
    /** 从库读结果允许进入缓存的最长寿命（秒）：11 分钟。 */
    public const SLAVE_CACHE_MAX_TTL_SECONDS = 660;

    public static function separated(): bool
    {
        return (bool) Config::get('database.connections.mysql.rw_separate', false);
    }

    /**
     * 缓存写入 TTL 上限。
     *
     * - 未开读写分离：原样返回；
     * - 已开：非正数（0/负数=永不过期/异常值）按上限 660，其余取 min(ttl, 660)。
     *
     * `$separated` 仅供单测直接覆盖两种分支，生产调用不传。
     */
    public static function capCacheTtl(int $ttl, ?bool $separated = null): int
    {
        $separated ??= self::separated();
        if (!$separated) {
            return $ttl;
        }

        if ($ttl <= 0) {
            return self::SLAVE_CACHE_MAX_TTL_SECONDS;
        }

        return min($ttl, self::SLAVE_CACHE_MAX_TTL_SECONDS);
    }
}
