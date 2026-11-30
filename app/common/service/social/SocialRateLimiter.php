<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Log;

/**
 * 互动与社交域统一限频器（阶段 9「互动与社交」计划任务包 9B 新增，v11
 * 取舍第 14 条：「所有上行写入（评论/留言/弹幕/聊天/私信）走同一个基于
 * Valkey 的限频器」）。**全阶段只允许这一份实现**——9C/9D/9E 的上行写入
 * 一律注入本类，禁止各域各写一套（审核会用 `grep` 核对）。
 *
 * 基于 Valkey 固定窗口计数（与 `UserAuthService`/`ContentVoteService`/
 * `UserRecordService` 里各自独立维护的同款 INCR+EXPIRE Lua 脚本同一种正确
 * 做法；这几处不抽公共基类的理由——诉求可能分叉——同样适用于本类，但本类
 * 恰恰是"诉求已经收敛、值得抽成共享服务"的那一份：调用方只需要「同一个域+
 * 同一个身份，窗口内最多 N 次」这一种语义，不需要 `ContentVoteService`
 * 那种"原子读旧写新改票"式的复杂状态机）。
 *
 * key 格式：`ratelimit:<域>:<身份>`（`cmsai:` 全局前缀由 `Cache::store('redis')`
 * 自动加，业务 key 不重复写，同 `docs/contracts/conventions.md` 第 7 节
 * 约定）。`<域>` 由调用方定义（如 `comment_post`），`<身份>` 同样由调用方
 * 传入——是按 `user_id` 还是按来源 IP 聚合，由各域自己的业务规则决定
 * （如评论提交按 v10 语义固定用来源 IP，见 `CommentService`），本类不关心
 * 身份串是怎么算出来的，只负责"这个身份串在这个域下这个窗口内已经用了几次"。
 *
 * **阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25）**：
 * `assert()`（评论/弹幕/私信/闲聊室/分享/留言板等全部上行写入共用的唯一
 * 入口，见类文档「全阶段唯一实现」一节）在 Valkey 不可用时判定为"已
 * 超限"，返回既有的 `too_many_requests` 429，不再让 `RedisException`
 * 冒泡成 500——与全局中间件 `ThrottleService`/`IpBlockService` 的
 * fail-open 语义相反，理由见  第 17 节「两层限流」的裁定。判据覆盖两种情形：本请求内更早的
 * 触达点已经通过共享驱动判定
 * 不可用（直接短路，不再等一次读超时）、以及本次调用自己首次撞见
 * `RedisException`（等一次读超时后判定）。只包在 `assert()` 这一层，
 * **不改 `incrementFixedWindow()`/`peek()` 本身**：`OpenApiQuotaService`
 * 直接调用公共方法 `incrementFixedWindow()` 做配额计数（不经
 * `assert()`），配额超限抛的是 `open_app_quota_exceeded` 而不是
 * `too_many_requests`，且"配额计数在 Valkey 故障时是否也要 fail-closed"
 * 是配额模块自己的决策，不在本次作者裁定范围内，因此下沉到共享方法会
 * 把不该管的行为也一并改掉。
 */
final class SocialRateLimiter
{
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /** `SET key NX EX ttl`：抢到返回 1，窗口已存在返回 0（v10 一枚 Cookie 的服务端等价物）。 */
    private const ACQUIRE_WINDOW_LUA = <<<'LUA'
        if redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[1]) then
            return 1
        end
        return 0
        LUA;

    public function __construct(private readonly Cache $cache)
    {
    }

    /**
     * v10 `cookie($name, 't', $seconds)` 冷却窗口的无状态等价物（任务包 P2a
     * 「留言与评论照 v10」）：同一 (域, 身份) 在 `$seconds` 秒内只放行第一次，
     * 之后一律 `too_many_requests`（`Retry-After` = 剩余秒数）。与 `assert()` 的
     * 区别：`assert()` 是「窗口内最多 N 次」的计数，本方法是「窗口内只能有 1
     * 次」的占位，抢到占位的那次请求负责在业务失败时 {@see releaseWindow()}
     * 归还（v10 只在保存成功后才种 Cookie）。`$seconds <= 0` 视为不限制。
     * Valkey 不可用时同 `assert()` fail-closed。键：`window:<域>:<身份>`。
     *
     * @throws ApiException too_many_requests
     */
    public function acquireWindow(string $domain, string $identity, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        $store = $this->store();

        $prefixedKey = $store->getCacheKey(self::windowKey($domain, $identity));

        try {
            $acquired = RawRedis::run($store, static function (\Redis $redis) use ($prefixedKey, $seconds): int {
                $result = $redis->eval(self::ACQUIRE_WINDOW_LUA, [$prefixedKey, (string) $seconds], 1);
                if ($result === false) {
                    throw new RedisCommandException('限流窗口占位失败');
                }

                return (int) $result;
            });
        } catch (RedisException|RedisCommandException $e) {
            self::logFailClosed($domain, $identity, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $seconds]);
        }

        if ($acquired !== 1) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $this->ttl(self::windowKey($domain, $identity), $seconds))]);
        }
    }

    /**
     * 归还 {@see acquireWindow()} 抢到的占位（业务未成功时调用）。
     */
    public function releaseWindow(string $domain, string $identity): void
    {
        try {
            $this->store()->delete(self::windowKey($domain, $identity));
        } catch (RedisException|RedisCommandException) {
            // 归还失败只会让调用方多等一个窗口，不影响业务结果。
        }
    }

    /**
     * @throws ApiException too_many_requests
     */
    public function assert(string $domain, string $identity, int $max, int $windowSeconds): void
    {
        if ($max <= 0 || $windowSeconds <= 0) {
            // 阈值/窗口配置为 0 视为"不限制"（调用方通常是站长把配置项调成
            // 0 表示关闭这条限流），不做进一步判断，避免窗口为 0 时 Lua 脚本
            // `EXPIRE ... 0` 产生"key 刚写入即被删除、计数天然失效"这类未定义
            // 行为。
            return;
        }

        $count = $this->incrementFixedWindowFailClosed($domain, $identity, $windowSeconds);

        if ($count > $max) {
            $key        = self::key($domain, $identity);
            $retryAfter = $this->ttl($key, $windowSeconds);

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
        }
    }

    /**
     * 「同一身份在 `ttlSeconds` 内只认第一次」的去重认领（P2b：v10 举报按
     * (用户, 目标 id) 24 小时去重，`Danmaku::report()`/`Chatroom::report()`
     * 的 `Cache::get` + `Cache::set(key, 1, 86400)`，v11 用原子计数代替
     * 先读后写）。复用 `incrementFixedWindow()` 的同一份 Lua：计数为 1 即
     * 首次认领成功，返回 true；窗口内再次调用返回 false。Valkey 不可用时
     * 与 `assert()` 同口径 fail-closed（抛 `too_many_requests`）。
     *
     * @throws ApiException too_many_requests（仅 Valkey 不可用时）
     */
    public function claimOnce(string $domain, string $identity, int $ttlSeconds): bool
    {
        return $this->incrementFixedWindowFailClosed($domain, $identity, $ttlSeconds) === 1;
    }

    /**
     * `assert()` 专用的 fail-closed 包装，见类文档「阶段 19V-3」一节：本
     * 请求内已判定不可用时直接短路抛出，不再等一次读超时；否则真正尝试
     * `incrementFixedWindow()`，命令级 `RedisException` 同样判定为已超限。
     * Retry-After 用 `$windowSeconds` 兜底（与既有 `ttl()` 的 fallback
     * 语义一致：拿不到真实剩余 TTL 时按整窗口算）。
     *
     * @throws ApiException too_many_requests
     */
    private function incrementFixedWindowFailClosed(string $domain, string $identity, int $windowSeconds): int
    {
        try {
            return $this->incrementFixedWindow($domain, $identity, $windowSeconds);
        } catch (RedisException|RedisCommandException $e) {
            self::logFailClosed($domain, $identity, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $windowSeconds]);
        }
    }

    private static function logFailClosed(string $domain, string $identity, string $reason): void
    {
        Log::record(
            sprintf('SocialRateLimiter 限流计数在 Valkey 不可用时判定为已超限（fail-closed）domain=%s identity=%s：%s', $domain, $identity, $reason),
            'warning',
        );
    }

    /**
     * 复用点（阶段 15「API 平台」计划任务包 15C「配额与限流」新增，取舍 3：
     * 「限流用既有 SocialRateLimiter 的同一范式」）：把 `assert()` 内部
     * "INCR 固定窗口计数"这一原子操作单独暴露成公共方法，供
     * `app\common\service\openapi\OpenApiQuotaService` 的配额计数复用**同一份
     * Lua 脚本**，不是另起一份手写的 INCR+EXPIRE。配额超限要抛的错误码
     * （`open_app_quota_exceeded`）与本类 `assert()` 固定抛出的
     * `too_many_requests` 不同，不能直接调用 `assert()`，因此拆出这个只做
     * 计数、不做比较/不抛异常的原子操作，由调用方自己决定阈值判断与错误码。
     *
     * key 格式与 `assert()` 一致：`ratelimit:<domain>:<identity>`——配额计数
     * 因此与限流计数共用同一个 key 命名空间前缀，这是复用同一份实现的直接
     * 代价（`domain` 只要与既有限流域名不冲突即可，`OpenApiQuotaService`
     * 用的是 `openapi_quota`/`openapi_quota_rejected`，与限流域名
     * `openapi_call` 三者互不相同）。窗口内多次调用会持续递增，不会在
     * 超过某个阈值后停止计数（同 `assert()` 的既有行为：INCR 后比较，
     * 不做 GET 再判断的非原子读改写）。
     *
     * @return int 本次 INCR 后的计数值（含本次调用）
     */
    public function incrementFixedWindow(string $domain, string $identity, int $windowSeconds): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey(self::key($domain, $identity));

        /** @var int $count */
        $count = RawRedis::run($store, static function (\Redis $redis) use ($prefixedKey, $windowSeconds): int {
            $result = $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $windowSeconds], 1);
            if ($result === false) {
                throw new RedisCommandException('限流计数失败');
            }

            return (int) $result;
        });

        return (int) $count;
    }

    /**
     * 固定窗口计数的剩余秒数（`Retry-After` 用，）：key 存在且有 TTL 取 TTL，否则（key 已过期、
     * Valkey 读失败）回落整个窗口长度。key 与 {@see incrementFixedWindow()} 一致。
     */
    public function fixedWindowRetryAfter(string $domain, string $identity, int $windowSeconds): int
    {
        return $this->ttl(self::key($domain, $identity), $windowSeconds);
    }

    /**
     * 只读窥视当前计数，不做 INCR（阶段 15C 新增，供 `usage` 端点展示用量，
     * 不消耗任何配额/限流额度）。key 不存在时返回 0（与"这个身份在这个域
     * 下还没有任何计数记录"语义一致，不区分"从未调用过"与"上一轮窗口的
     * 计数已经过期回收"）。
     */
    public function peek(string $domain, string $identity): int
    {
        /** @var int|string|null $value */
        $value = $this->store()->get(self::key($domain, $identity));

        return $value === null ? 0 : (int) $value;
    }

    private static function key(string $domain, string $identity): string
    {
        return 'ratelimit:' . $domain . ':' . $identity;
    }

    private static function windowKey(string $domain, string $identity): string
    {
        return 'window:' . $domain . ':' . $identity;
    }

    private function ttl(string $key, int $window): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);

        try {
            $ttl = RawRedis::run($this->store(), static function (\Redis $redis) use ($prefixedKey): int {
                /** @var int|false $result */
                $result = $redis->ttl($prefixedKey);
                if ($result === false) {
                    throw new RedisCommandException('读取限流窗口过期时间失败');
                }

                return $result;
            });
        } catch (RedisException|RedisCommandException) {
            return $window;
        }

        return $ttl > 0 ? $ttl : $window;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
