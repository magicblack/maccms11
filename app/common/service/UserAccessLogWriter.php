<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use RedisException;
use think\Cache;

/**
 * 前台风控日志（`user_access_log`）的统一异步写入入口（，从 `UserAuthService::logAccess()` 抽出，
 * 供登录/注册与购买等多个 Service 共用）。
 *
 * 只把增量记进 `CounterBuffer`（缓冲名 `user_access_log`，见 `config/buffer.php`），真正落库由
 * `php think buffer:flush user_access_log` 完成（`UserAccessLogFlusher`）。`CounterBuffer::incr()` 本身
 * 「永不抛」（见该类注释），所以本类不再包 try/catch。
 *
 * `action` 取值：`login`/`login_fail`/`register`（`UserAuthService`）与 `buy`（`ContentUnlockService`，v10
 * `UserAccessLog::record('buy', ...)`）。`mid` 是 v10 的模块数值（1 视频、2 文章、12 漫画，见
 * `app\\common\\service\\search\\MeiliMid`），账号级事件恒为 0；`rid` 是内容 id，账号级事件恒为 0。
 *
 * **member 编码**：`"<action>|<user_id>|<ip>|<mid>|<rid>|<base64(user_name)>"`（6 段；`UserAccessLogFlusher` 同时
 * 兼容  之前的旧 4 段格式 `"<action>|<user_id>|<ip>|<base64(user_name)>"`，发布瞬间缓冲里可能还有）。
 * `user_name` 是攻击者可控的自由文本（尤其 login_fail，账号可能根本不存在），用 base64 编码后再拼进 member，
 * 避免其中出现的 `|` 破坏分段；base64 字母表不含 `|`，所以刷写时可以放心按 `|` 全量切分、严格校验段数。
 *
 * **写入前的三道门（，v10 `UserAccessLog::record()` 的 `enabled()`/`throttleMin()`/`failIpCapMax()`，所有动作统一经过，
 * 不在各调用点各写一份）**，配置键都在 `monitor` scope（`ConfigService::SCOPES['monitor']`）：
 * 1. 总开关 `user_access_log_enabled`（缺省视为开）：关闭则一律不写；
 * 2. 节流 `user_access_throttle_min`（0 = 不节流，0–1440 钳制）：同 (动作, IP, 身份) 在窗口内只记一条。身份：`login_fail` 用
 *    **小写账号名**（刻意不含 UA，且必须含账号名，避免同一来源针对多个账号的撞库被合并成一条）；其它事件用 `user_id`
 *    （v10 的 `|ua_hash` 分量，v11 不采集 UA，恒为空串，与 v10 在 UA 为空时等价）；
 * 3. `login_fail` 二级封顶 `user_access_fail_ip_window`/`user_access_fail_ip_cap`（0 = 不封顶）：一级节流键含账号名，攻击者用字典
 *    轮换用户名即可绕过，所以对同一 IP 在窗口内可写入的 `login_fail` 条数再加硬上限，到顶静默丢弃。
 *
 * **`login_fail` 的 `user_id` 恒为 0**（v10 `UserAccessLog.php:124-130`）：它永远是「未验证的尝试」，记真实 `user_id` 会让攻击者
 * 把自己的 IP 关联到受害者账号名下，污染后台关联研判。入口在这里强制，不信任调用方传入值。
 *
 * **与 v10 的差异（架构强制，类别 1）**：v10 在写库成功后才设置节流标记，并对 `user_access_log` 表 `count()` 做封顶。v11 写入走
 * `CounterBuffer`（行要到刷写时才落库，表里的数是滞后的，且 `CounterBuffer::incr()` 永不抛、无法知道写入是否成功），所以：
 * 节流标记在写缓冲**之前**用 `SET NX EX` 设置（至多一次）；封顶用 Valkey 固定窗口计数器，不查表。节流标记与计数器都在
 * Valkey，不落本地磁盘。Valkey 不可用（含「本请求内已判定不可用」的短路）时一律 fail-open：照写，宁可多记，不阻塞业务主流程。
 */
final class UserAccessLogWriter
{
    public const LOGIN_FAIL = 'login_fail';

    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    private const MAX_USER_NAME_LENGTH = 60;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    public function record(string $action, int $userId, string $userName, string $ip, int $mid = 0, int $rid = 0): void
    {
        $cfg = $this->configService->get('monitor');

        // 1. 总开关（缺省视为开）。
        if (!(bool) $cfg['user_access_log_enabled']) {
            return;
        }

        $userName = mb_substr(trim($userName), 0, self::MAX_USER_NAME_LENGTH);

        // login_fail 永远是「未验证的尝试」：user_id 恒 0，不采用调用方传入值（v10 同）。
        if ($action === self::LOGIN_FAIL) {
            $userId = 0;
        }

        // 2. 节流。
        $throttleKey = null;
        $throttleMin = (int) $cfg['user_access_throttle_min'];
        if ($throttleMin > 0) {
            $identity    = $action === self::LOGIN_FAIL ? strtolower($userName) : $userId . '|';
            $throttleKey = 'ual:throttle:' . md5($action . '|' . $ip . '|' . $identity);

            if ($this->isThrottled($throttleKey)) {
                return;
            }
        }

        // 3. login_fail 二级封顶（在节流之后：被节流的请求不计入封顶，同 v10 的先后顺序）。
        $capMax = (int) $cfg['user_access_fail_ip_cap'];
        if ($action === self::LOGIN_FAIL && $ip !== '' && $capMax > 0
                                         && $this->failCapExceeded($ip, $capMax, (int) $cfg['user_access_fail_ip_window'])) {
            return;
        }

        if ($throttleKey !== null && !$this->claimThrottle($throttleKey, $throttleMin * 60)) {
            return;
        }

        $member = sprintf('%s|%d|%s|%d|%d|%s', $action, $userId, $ip, $mid, $rid, base64_encode($userName));

        $this->counterBuffer->incr('user_access_log', $member, 'count', 1);
    }

    /** 节流标记是否已存在（只读）。Valkey 不可用 fail-open（视为未节流）。 */
    private function isThrottled(string $key): bool
    {
        try {
            $store = $this->cache->store('redis');
            return RawRedis::run($store, fn (\Redis $redis): bool => (bool) $redis->exists($store->getCacheKey($key)));
        } catch (RedisException|RedisCommandException) {
            return false;
        }
    }

    /**
     * 原子占用节流窗口（`SET NX EX`）。返回 `false` 表示并发的另一次已抢先占用（本次不写）；Valkey 不可用返回 `true`（fail-open）。
     */
    private function claimThrottle(string $key, int $seconds): bool
    {
        try {
            $store = $this->cache->store('redis');
            return RawRedis::run($store, function (\Redis $redis) use ($store, $key, $seconds): bool {
                $redis->clearLastError();
                $result = $redis->set($store->getCacheKey($key), '1', ['nx', 'ex' => $seconds]);
                if ($result === false && $redis->getLastError() !== null) {
                    throw new RedisCommandException('风控日志节流标记写入失败');
                }

                return $result !== false;
            });
        } catch (RedisException|RedisCommandException) {
            return true;
        }
    }

    /**
     * 同一 IP 在窗口内已写入的 `login_fail` 条数是否已达上限（固定窗口计数器，首次命中时设过期）。计数失败时放行（宁可多记）。
     */
    private function failCapExceeded(string $ip, int $max, int $windowSeconds): bool
    {
        try {
            $store = $this->cache->store('redis');
            $key   = $store->getCacheKey('ual:failcap:' . md5($ip));
            $count = RawRedis::run($store, function (\Redis $redis) use ($key, $windowSeconds): int {
                $result = $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$key, (string) max(1, $windowSeconds)], 1);
                if (!is_int($result)) {
                    throw new RedisCommandException('风控日志封顶计数失败');
                }

                return $result;
            });

            return $count > $max;
        } catch (RedisException|RedisCommandException) {
            return false;
        }
    }
}
