<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\ClientIp;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 会员 AI **写**接口（生图 / 语音转写 / AI 片单）的按会员 + 按 IP 双键限流。
 *
 * 这三个端点一次点击就是一次真实上游调用或一次入队，站点级预算只有 `ai.daily_call_limit`
 * 一道**全站共享**闸门：单个会员（被盗账号、批量注册账号）短时间连刷就能把当日预算打光，
 * 全站 AI 功能当天不可用。本类补的就是这道按身份/来源的频率闸门。
 *
 * ## 两个桶，任一超限即拒绝
 *
 * - `member:<user_id>`：会员维度，挡住「同一个账号换 IP 连刷」；
 * - `ip:<ClientIp::rateLimitBucket()>`：IP 维度，挡住「同一来源批量注册/盗号多账号轮刷」。
 *
 * 两个桶**各自独立计数**，同一个请求同时消耗两份预算（会员桶 + IP 桶），任一桶达到上限即
 * 拒绝；`retry_after` 取两个桶里更长的等待时间。IP 桶按来源共享，因此同一 NAT 出口下的
 * 多个会员会合计计入 IP 预算（这正是「批量注册账号」场景需要的语义），而会员维度仍各自独立。
 *
 * ## 计数方式
 *
 * 与 `AiChatLimiter::checkHit()` 同一套 Valkey 滑动窗口（ZSET 按时间戳计分，成员带随机后缀，
 * 同一秒多次命中不互相覆盖），但两个桶在同一条 Lua 里完成：一次往返、原子判定，不会出现
 * 「会员桶记上了、IP 桶没记」的半推半就状态。
 *
 * ## 降级：fail-closed 503
 *
 * 与 `AiChatLimiter` 同口径：Valkey 不可用时**拒绝**（`ai_chat_circuit_open`，503），不放行。
 * 本类护的是计费的上游调用与队列预算，状态读不出来时放行等于把限流悄悄关掉。
 *
 * 无状态：计数只在 Valkey，不写节点本地磁盘（规范第十章）。
 */
final class MemberWriteRateLimit
{
    /** 配置缺失时的兜底，与 `ConfigService` 出厂值一致（20 次 / 60 秒）。 */
    public const DEFAULT_MAX = 20;

    public const DEFAULT_WINDOW_SECONDS = 60;

    private const KEY_PREFIX = 'ai_member_write:';

    /**
     * `KEYS[1]`=会员桶，`KEYS[2]`=IP 桶；`ARGV[1]`=now、`ARGV[2]`=window、`ARGV[3]`=limit、
     * `ARGV[4]`=本次请求唯一成员（同一秒内多次请求不覆盖）。返回 {是否放行, retry_after}。
     */
    private const SLIDING_LUA = <<<'LUA'
        local now = tonumber(ARGV[1])
        local window = tonumber(ARGV[2])
        local limit = tonumber(ARGV[3])
        local member = ARGV[4]

        local function slide(key)
            redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window)
            local count = redis.call('ZCARD', key)
            if count >= limit then
                local oldest = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
                local retry = window - (now - tonumber(oldest[2]))
                if retry < 1 then retry = 1 end
                return 0, retry
            end
            redis.call('ZADD', key, now, member)
            redis.call('EXPIRE', key, window)
            return 1, 0
        end

        local okMember, retryMember = slide(KEYS[1])
        local okIp, retryIp = slide(KEYS[2])

        local allowed = 1
        if okMember == 0 or okIp == 0 then allowed = 0 end

        local retry = retryMember
        if retryIp > retry then retry = retryIp end

        return {allowed, retry}
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 消费一次会员写接口预算；超限抛 429（`ai_rate_limited`，带 `Retry-After`）。
     *
     * @throws ApiException ai_rate_limited（429）；ai_chat_circuit_open（503，Valkey 不可用）
     */
    public function assertAllowed(int $userId, string $ip, ?int $now = null): void
    {
        $decision = $this->consume($userId, $ip, $now);

        if (!$decision['allowed']) {
            throw new ApiException(
                ErrorCode::AiRateLimited,
                null,
                ['Retry-After' => (string) $decision['retry_after']],
            );
        }
    }

    /**
     * 消费一次预算，不抛限流异常（测试与需要自己决定降级行为的调用方用）。
     *
     * @return array{allowed: bool, retry_after: int} 放行时 `retry_after` 为 0
     *
     * @throws ApiException ai_chat_circuit_open（Valkey 不可用）
     */
    public function consume(int $userId, string $ip, ?int $now = null): array
    {
        $cfg = $this->configService->get('ai_search');

        // 读取侧下界/上界与 ConfigService 的 min/max 一致；删掉钳制会让越界的存量配置直接放行或全拒。
        $max    = self::clamp((int) ($cfg['member_write_rate_max'] ?? self::DEFAULT_MAX), 0, 500);
        $window = self::clamp((int) ($cfg['member_write_rate_window'] ?? self::DEFAULT_WINDOW_SECONDS), 10, 3600);

        // 0 = 关闭：一次 Valkey 都不触达。
        if ($max === 0) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        $now ??= time();
        $store = $this->cache->store('redis');
        $key   = $store->getCacheKey(self::KEY_PREFIX . 'member:' . $userId);
        $ipKey = $store->getCacheKey(self::KEY_PREFIX . 'ip:' . hash('sha256', ClientIp::rateLimitBucket($ip)));

        try {
            /** @var array{0: int, 1: int} $r */
            $r = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->eval(self::SLIDING_LUA, [
                $key,
                $ipKey,
                (string) $now,
                (string) $window,
                (string) $max,
                $now . ':' . $userId . ':' . bin2hex(random_bytes(4)),
            ], 2));
        } catch (Throwable $e) {
            // fail-closed：与 AiChatLimiter 同口径，读不出计数时宁拒不放。
            Log::warning('member_ai_write.limiter_unavailable ' . $e->getMessage());

            throw new ApiException(ErrorCode::AiChatCircuitOpen);
        }

        return ['allowed' => (int) $r[0] === 1, 'retry_after' => max(1, (int) $r[1])];
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
