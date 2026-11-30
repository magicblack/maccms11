<?php

declare(strict_types=1);

namespace app\common\cache;

use Redis;
use RedisException;
use think\Cache;
use think\facade\Log;

/**
 * 跨请求单飞：同一个缓存 key 未命中时，只允许一个请求去算，其余请求等它的结果。
 *
 * 用 Valkey `SET key token NX EX ttl` 抢锁、Lua 脚本比对 token 再删（同
 * `app\common\service\search\MeiliOperationLock` 的既有写法）。锁只落在 Valkey 上，
 * **不写任何节点本地磁盘**（规范第十章）；锁 key 由调用方给固定字符串，不经
 * `CacheKey` 那套「按域整体失效」的领域缓存语义——单飞锁的生命周期是「一次计算」，
 * 与内容域的版本号无关，跟着域版本号失效会让并发的等待者各自算出不同结论。
 *
 * ## 降级
 *
 * Valkey 不可用时不抛异常：{@see acquire()} 返回 `false`（与「别人持锁」的 `null`
 * 区分开），调用方据此**直接算自己的**，不进入等待——否则 Valkey 一次故障就会让每个
 * 请求白等一个等待窗口，比不做单飞更糟。这与 `CacheKey::get()`/`put()`「读失败按未
 * 命中、写失败放弃回写」的降级口径一致（见 `CacheKey` 类文档）。
 */
final class SingleFlight
{
    /** `TYPE` 返回的 string 类型序号（phpredis 的 `Redis::REDIS_STRING`，这里写常量避免依赖扩展常量是否已声明）。 */
    private const REDIS_TYPE_STRING = 1;

    /** `KEYS[1]`=锁 key，`ARGV[1]`=调用方持有的 token；值相等才删，避免误删 TTL 过期后别人抢到的新锁。 */
    private const RELEASE_LUA = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(private readonly Cache $cache)
    {
    }

    /**
     * 抢锁。
     *
     * @param int $ttlSeconds 锁的兜底 TTL：正常路径由调用方 `release()`，这个值只兜住
     *                        「进程被信号杀死 / 致命错误来不及 `finally`」的场景
     *
     * @return string|false|null 抢到返回 token（必须 {@see release()}）；`null` 表示别人持锁
     *                           （调用方应读缓存、等赢家）；`false` 表示 Valkey 不可用、锁键类型
     *                           不对（脏键已删除）等无法单飞的情况（调用方应直接算，不等待）
     */
    public function acquire(string $key, int $ttlSeconds): string|false|null
    {
        $token = bin2hex(random_bytes(16));
        $store = $this->cache->store('redis');
        $full  = $store->getCacheKey($key);

        try {
            /** @var bool $acquired phpredis `set()` 传选项数组时按 `bool` 返回是否成功 */
            $acquired = RawRedis::run($store, static function (Redis $handler) use ($full, $token, $ttlSeconds): bool {
                $handler->clearLastError();
                $result = $handler->set($full, $token, ['NX', 'EX' => $ttlSeconds]);
                if ($result === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('单飞锁申请失败');
                }

                return $result;
            });
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("SingleFlight::acquire() 读取 Valkey 失败，本次不做单飞直接计算：key={$key}，" . $e->getMessage());

            return false;
        }

        if ($acquired) {
            return $token;
        }

        // ：`SET NX` 返回 false 有两种含义——「别人持锁」与「这个键已存在但类型不是
        // string（被别的写入弄脏：list/hash/...）」。phpredis 在后一种情况下也只返回 false、
        // `getLastError()` 未必有值，光看返回值会把脏键当成「有人持锁」，让调用方白等一个
        // 等待窗口后报 429/降级——issue 要求三种 Valkey 异常下都不 500、不无限挂起。
        // 这里用 `TYPE` 区分：string = 正常持锁（返回 `null`）；其它已存在的类型 = 脏键，删掉
        // 并当作「Valkey 不可用」（返回 `false`，调用方直接算），不把脏键留成永久性 429。
        try {
            $type = RawRedis::run($store, static fn (Redis $handler): mixed => $handler->type($full));
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("SingleFlight::acquire() 判定锁键类型失败，本次不做单飞直接计算：key={$key}，" . $e->getMessage());

            return false;
        }

        if (!is_int($type)) {
            // 连 `TYPE` 都拿不到明确结果：按 Valkey 不可用处理，直接算，不删任何键。
            return false;
        }
        if ($type === self::REDIS_TYPE_STRING) {
            return null;
        }

        Log::warning("SingleFlight::acquire() 锁键类型不是 string（type={$type}），删除脏键并本次直接计算：key={$key}");
        try {
            RawRedis::run($store, static fn (Redis $handler): int => (int) $handler->del($full));
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("SingleFlight::acquire() 删除脏锁键失败：key={$key}，" . $e->getMessage());
        }

        return false;
    }

    /**
     * 释放锁；`$token` 必须是 {@see acquire()} 返回的那个值。释放失败只记 warning、不向上抛：
     * 锁本身有 TTL 兜底，最坏结果是后续请求多等一个锁 TTL，而不是让一次热搜读取 500。
     */
    public function release(string $key, string $token): void
    {
        $store = $this->cache->store('redis');
        $full  = $store->getCacheKey($key);

        try {
            RawRedis::run($store, static function (Redis $handler) use ($full, $token): void {
                if ($handler->eval(self::RELEASE_LUA, [$full, $token], 1) === false) {
                    throw new RedisCommandException('单飞锁释放失败');
                }
            });
        } catch (RedisException|RedisCommandException $e) {
            Log::warning("SingleFlight::release() 释放 Valkey 锁失败，等 TTL 自然过期：key={$key}，" . $e->getMessage());
        }
    }

    /**
     * 等待赢家把结果写进缓存。
     *
     * 轮询间隔 20ms、总窗口 5 秒：线上这两条查询都是几百毫秒级，5 秒足够；赢家结束
     * （锁消失）却仍无缓存时提前退出（返回 `null`），交给调用方自己算一次——不能因为
     * 一次异常把 8 个并发请求都挂在等待上。Valkey 不可用时 `$read` 恒 `null`、
     * {@see isLocked()} 恒 `false`，第一次循环就退出，不会白等。
     *
     * @param callable(): mixed $read 读缓存；返回 `null` 表示仍未命中
     * @param float             $timeoutSeconds 总等待窗口（秒）
     * @param int               $pollMicroseconds 轮询间隔（微秒）
     *
     * @return mixed 赢家写进缓存的值（数组）；窗口内没等到返回 `null`
     */
    public function await(string $lockKey, callable $read, float $timeoutSeconds = 5.0, int $pollMicroseconds = 20000): mixed
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            usleep($pollMicroseconds);
            $cached = $read();
            if (is_array($cached)) {
                return $cached;
            }
            if (!$this->isLocked($lockKey)) {
                return null;
            }
        } while (microtime(true) < $deadline);

        return null;
    }

    /**
     * 锁是否仍被某个请求持有；等待方用它判断「赢家已经结束但没写出缓存」（计算抛异常等），
     * 这种情况不该继续干等。Valkey 不可用时返回 `false`（当作没人持锁，让调用方自行计算）。
     */
    public function isLocked(string $key): bool
    {
        $store = $this->cache->store('redis');

        try {
            return (bool) $store->has($key);
        } catch (RedisException $e) {
            Log::warning("SingleFlight::isLocked() 读取 Valkey 失败，按无人持锁处理：key={$key}，" . $e->getMessage());

            return false;
        }
    }
}
