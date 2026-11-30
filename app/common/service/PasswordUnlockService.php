<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;

/**
 * 影片/文章/漫画「密码」一路校验（阶段 6A「播放/阅读/下载流程」计划）。
 *
 * v10 对照：`index/controller/Ajax.php::pwd()`（`mid∈{1,2}`、`type∈{1,4,5}`，
 * session 去重 + 5 秒频控）。v11 不用 session（无状态、前台鉴权是 Bearer
 * token 而非 cookie），解锁证据与频控计数器都存 Valkey，key 按
 * `ClientIdentity::resolve()` 算出的身份（登录会员 `u:<id>`／游客
 * `ip:<bucket>`）区分，与阶段 6 总计划 v11 取舍第 3 条的身份判定口径一致。
 *
 * **频控照 v10（任务包 PS D4）**：v10 `Vod::verify_pwd()`（api :796-797）、
 * `Ajax::pwd()`（:537-544）先查「已验证」session（命中 -> 1002，见兼容层
 * `LegacyContentInteraction::verifyPwd()`），再调 `mac_get_time_span("last_pwd")`
 * （`common.php:723-733`）：读 session 里上一次校验时间、**无论结果如何都刷新为
 * 现在**，两次校验间隔 < 5 秒 -> 1003。这是「一个身份一个计时器」——不分内容、
 * 错误密码也算一次。v11 无 PHP session，等价物是 Valkey 里按身份的一枚 5 秒
 * 键：不存在则放行并设 5 秒，存在则刷新为 5 秒并抛 `too_many_requests`
 * （`assertMinInterval()`）。v11 早先自加的「同身份同内容 5 分钟最多 10 次」改为
 * 可选（`security.password_attempt_limit`，默认关闭）。
 *
 * 只做「密码」这一路：字段（`pwd`/`pwd_play`/`pwd_down`）是否非空、是否与
 * 提交值相等。`points`/`points_play`/`points_down`/`group_id` 这几个维度
 * 依赖积分体系/会员组权限，分别归阶段 11／阶段 7，本类完全不碰——调用方
 * （各 PublicService）在判定"是否已解锁到可以展示地址"时，密码通过只是
 * 必要条件之一，还要另行确认 points/group 均未命中。
 *
 * 解锁证据 TTL 与前台会员 token TTL（`UserAuthService::TOKEN_TTL`）取相同的
 * 7200 秒——两者都近似"一次会话"的量级，没有强关联，独立取值，各自维护。
 */
final class PasswordUnlockService
{
    private const UNLOCK_TTL = 7200;

    /**
     * 可选频控（`security.password_attempt_limit` 开启才生效，默认关闭）：同一
     * 身份对同一内容的同一路密码，5 分钟内最多尝试 10 次。v10 没有这条，只有
     * 下面的 5 秒间隔；10 位字符的密码字段短到有暴力枚举可行性，站长可自行打开
     * 这条更严的限制。
     */
    private const ATTEMPT_WINDOW = 300;
    private const ATTEMPT_MAX    = 10;

    /** v10 `mac_get_time_span("last_pwd")` 的 5 秒间隔。 */
    private const MIN_INTERVAL = 5;

    /**
     * 5 秒间隔计时器：键不存在 -> 设 5 秒放行（返回 0）；键已存在 -> 刷新为
     * 5 秒并拒绝（返回 1）。对应 v10 `mac_get_time_span()` 每次调用都把 session
     * 时间刷新为现在。KEYS[1] = 计时键，ARGV[1] = 秒数。
     */
    private const INTERVAL_LUA = <<<'LUA'
        local existed = redis.call('EXISTS', KEYS[1])
        redis.call('SET', KEYS[1], '1', 'EX', ARGV[1])
        return existed
        LUA;

    /**
     * 固定窗口原子计数，与 UserAuthService::INCR_FIXED_WINDOW_LUA 同一种正确
     * 做法，独立维护一份（本仓库既定风格：跨域安全计数器不抽公共基类）。
     */
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /** @var array<string, array{table: string, column: string}> */
    private const TARGETS = [
        'vod:view'   => ['table' => 'vod', 'column' => 'pwd'],
        'vod:play'   => ['table' => 'vod', 'column' => 'pwd_play'],
        'vod:down'   => ['table' => 'vod', 'column' => 'pwd_down'],
        'art:view'   => ['table' => 'art', 'column' => 'pwd'],
        'manga:view' => ['table' => 'manga', 'column' => 'pwd'],
    ];

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 校验密码；匹配成功则为该身份写入解锁证据。
     *
     * @throws ApiException too_many_requests / not_found / password_not_required / password_incorrect
     */
    public function verify(string $mid, string $type, int $id, string $pwd, string $identity): void
    {
        $target = self::TARGETS[$mid . ':' . $type] ?? null;
        if ($target === null) {
            throw new \InvalidArgumentException('unknown password target: ' . $mid . ':' . $type);
        }

        $this->assertMinInterval($identity);

        if ($this->attemptLimitEnabled()) {
            $attemptKey   = 'pwdattempt:' . $mid . ':' . $type . ':' . $id . ':' . $identity;
            $attemptCount = $this->incrementFixedWindow($attemptKey, self::ATTEMPT_WINDOW);

            if ($attemptCount > self::ATTEMPT_MAX) {
                $retryAfter = $this->ttl($attemptKey);

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
            }
        }

        // 照 v10 `Ajax::pwd()`：`infoData()` 只经 `RecycleBinTrait::
        // mergeRecycleWhere()` 排除回收站，不看审核 `status`（任务包 P1）；
        // 回收站内（含不存在）的内容不参与密码比对，直接 404。
        /** @var string|null $stored */
        $stored = Db::name($target['table'])->where('id', $id)->whereNull('recycled_at')->value($target['column']);

        if ($stored === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $stored = (string) $stored;

        if ($stored === '') {
            throw new ApiException(ErrorCode::PasswordNotRequired);
        }

        if (!hash_equals($stored, $pwd)) {
            throw new ApiException(ErrorCode::PasswordIncorrect);
        }

        try {
            $store = $this->store();
            $saved = RawRedis::run($store, function (\Redis $redis) use ($store, $mid, $type, $id, $identity): bool {
                $redis->clearLastError();
                $result = $store->set(self::unlockKey($mid, $type, $id, $identity), 1, self::UNLOCK_TTL);
                if ($redis->getLastError() !== null) {
                    throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
                }

                return $result;
            });
            if (!$saved) {
                throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
            }
        } catch (RedisException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * v10 `mac_get_time_span("last_pwd") < 5`：同一身份两次校验（不论内容、不论对错）
     * 间隔不足 5 秒 -> `too_many_requests`；每次调用都把计时刷新为现在。Valkey
     * 不可用时同其它限流 fail-closed。
     *
     * @throws ApiException too_many_requests
     */
    private function assertMinInterval(string $identity): void
    {
        $key   = 'pwdspan:' . $identity;
        $store = $this->store();

        try {
            $existed = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::INTERVAL_LUA, [$store->getCacheKey($key), (string) self::MIN_INTERVAL], 1));
            if ($existed === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::MIN_INTERVAL]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::MIN_INTERVAL]);
        }

        if ($existed === 1) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::MIN_INTERVAL]);
        }
    }

    private function attemptLimitEnabled(): bool
    {
        $cfg = $this->configService->get('security');

        return (bool) ($cfg['password_attempt_limit'] ?? false);
    }

    public function isUnlocked(string $mid, string $type, int $id, string $identity): bool
    {
        $store = $this->store();
        try {
            return RawRedis::run($store, function (\Redis $redis) use ($store, $mid, $type, $id, $identity): bool {
                $redis->clearLastError();
                $value = $store->get(self::unlockKey($mid, $type, $id, $identity));
                if ($redis->getLastError() !== null) {
                    throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
                }

                return $value !== null;
            });
        } catch (RedisException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 密码尝试频控在 Valkey 挂起时判定为"已超限"，返回既有 429，不再让
     * `RedisException` 冒泡成 500。先查请求内短路标记
     * （`TimeoutAwareRedis::isUnavailableThisRequest()`），命中就不再触碰
     * socket 直接判定超限；否则真正尝试一次，命令级失败同样判定超限。
     *
     * @throws ApiException too_many_requests
     */
    private function incrementFixedWindow(string $key, int $window): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey($key);

        try {
            /** @var int|false $count */
            $count = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $window], 1));
            if ($count === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
        }

        return (int) $count;
    }

    private static function logFailClosed(string $key, string $reason): void
    {
        Log::record(
            sprintf('PasswordUnlockService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $ttl         = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($prefixedKey));

        return is_int($ttl) && $ttl > 0 ? $ttl : self::ATTEMPT_WINDOW;
    }

    private static function unlockKey(string $mid, string $type, int $id, string $identity): string
    {
        return 'pwdok:' . $mid . ':' . $type . ':' . $id . ':' . $identity;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
