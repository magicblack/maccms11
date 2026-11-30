<?php

declare(strict_types=1);

namespace app\common\cache;

use app\common\cache\driver\TimeoutAwareRedis;
use Redis;
use RedisException;
use think\cache\Driver;

final class RawRedis
{
    /**
     * @template TResult
     *
     * @param callable(Redis): TResult $callback
     *
     * @return TResult
     */
    public static function run(Driver $store, callable $callback): mixed
    {
        if ($store instanceof TimeoutAwareRedis) {
            return $store->runRaw($callback);
        }

        $handler = $store->handler();
        if (!$handler instanceof Redis) {
            throw new RedisException('共享缓存驱动不是 phpredis 连接');
        }

        return $callback($handler);
    }
}
