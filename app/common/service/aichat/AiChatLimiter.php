<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use think\Cache;
use think\cache\Driver;
use think\facade\Log;
use Throwable;

/**
 * AI 对话的四道门槛与每请求外呼账本。
 *
 * v10 用 `runtime/ai_chat_rl/*.json` + `flock`——节点本地磁盘，违反无状态铁律；这里全部换成 Valkey，语义逐项照 v10：
 *
 * - {@see checkHit()}：按 IP 的滑动窗口（`rate_limit_enabled` 关闭则放行；窗口 `max(10, rate_limit_window)`、上限 `max(1, rate_limit_max)`，
 *   超限 `retry_after = window - (now - 最早一次)`，至少 1）。
 * - {@see checkSession()}：匿名身份的滑动窗口（上限 `max(1, anon_captcha_after)`、窗口 `max(60, rate_limit_window)`），超限即「需要验证码」。
 * - {@see checkDailyBudget()}：全站按日预算（`daily_budget <= 0` 不限；达到上限拒绝，不再计数）。
 * - {@see checkCircuit()} / {@see recordLlmCall()}：熔断。连续失败达 `circuit_fail_threshold` 打开 `circuit_hold_seconds`（至少 30）；
 *   到期后半开放行一次，探测失败（失败计数仍在阈值之上）立刻再打开，成功清零。
 *
 * **偏离 v10**：(类别 1，架构强制) 状态在 Valkey；v10 在文件锁失败时放行，这里 Valkey 不可用时**拒绝**（`ai_chat_circuit_open`，503）——
 * 这四道门槛护的是计费的外呼，状态读不出来时放行等于没有预算。{@see recordLlmCall()} 只是记账，失败只记日志。
 * 所有原子操作都是单条 Lua，不做读后写。
 */
final class AiChatLimiter
{
    /** 滑动窗口：返回 {1|0, retry_after, 当前计数}。成员带随机后缀，同一秒内多次命中不会互相覆盖。 */
    private const SLIDING_LUA = <<<'LUA'
        local now = tonumber(ARGV[1])
        local window = tonumber(ARGV[2])
        local limit = tonumber(ARGV[3])
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - window)
        local count = redis.call('ZCARD', KEYS[1])
        if count >= limit then
            local oldest = redis.call('ZRANGE', KEYS[1], 0, 0, 'WITHSCORES')
            local retry = window - (now - tonumber(oldest[2]))
            if retry < 1 then retry = 1 end
            return {0, retry, count}
        end
        redis.call('ZADD', KEYS[1], now, ARGV[4])
        redis.call('EXPIRE', KEYS[1], window)
        return {1, 0, count + 1}
        LUA;

    private const DAILY_LUA = <<<'LUA'
        local used = tonumber(redis.call('GET', KEYS[1]) or '0')
        if used >= tonumber(ARGV[1]) then
            return {0, used}
        end
        used = redis.call('INCR', KEYS[1])
        if used == 1 then
            redis.call('EXPIRE', KEYS[1], 172800)
        end
        return {1, used}
        LUA;

    private const CIRCUIT_CHECK_LUA = <<<'LUA'
        local now = tonumber(ARGV[1])
        local threshold = tonumber(ARGV[2])
        local streak = tonumber(redis.call('HGET', KEYS[1], 'fail_streak') or '0')
        local openUntil = tonumber(redis.call('HGET', KEYS[1], 'open_until') or '0')
        if openUntil > 0 and now < openUntil then
            return {0, 'open'}
        end
        if openUntil > 0 and now >= openUntil then
            redis.call('HSET', KEYS[1], 'open_until', 0)
            return {1, 'half_open'}
        end
        if streak >= threshold then
            return {1, 'near_open'}
        end
        return {1, 'ok'}
        LUA;

    private const CIRCUIT_RECORD_LUA = <<<'LUA'
        if ARGV[1] == '1' then
            redis.call('HSET', KEYS[1], 'fail_streak', 0, 'open_until', 0)
            return 1
        end
        local streak = redis.call('HINCRBY', KEYS[1], 'fail_streak', 1)
        if streak >= tonumber(ARGV[2]) then
            redis.call('HSET', KEYS[1], 'open_until', tonumber(ARGV[3]) + tonumber(ARGV[4]))
        end
        return 0
        LUA;

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array{allowed: bool, retry_after: int}
     *
     * @throws ApiException ai_chat_circuit_open（Valkey 不可用）
     */
    public function checkHit(string $ip): array
    {
        $cfg = $this->cfg();
        if (!(bool) $cfg['rate_limit_enabled']) {
            return ['allowed' => true, 'retry_after' => 0];
        }
        $window = max(10, (int) $cfg['rate_limit_window']);
        $max    = max(1, (int) $cfg['rate_limit_max']);

        [$ok, $retry] = $this->sliding('ai_chat:hit:' . $ip, $window, $max);

        return ['allowed' => $ok, 'retry_after' => $retry];
    }

    /**
     * @return array{allowed: bool, retry_after: int}
     *
     * @throws ApiException ai_chat_circuit_open
     */
    public function checkSession(string $identity): array
    {
        $cfg    = $this->cfg();
        $limit  = max(1, (int) $cfg['anon_captcha_after']);
        $window = max(60, (int) $cfg['rate_limit_window']);

        [$ok, $retry] = $this->sliding('ai_chat:sess:' . hash('sha256', $identity), $window, $limit);

        return ['allowed' => $ok, 'retry_after' => $retry];
    }

    /**
     * @return array{allowed: bool, used: int, limit: int}
     *
     * @throws ApiException ai_chat_circuit_open
     */
    public function checkDailyBudget(): array
    {
        $limit = (int) $this->cfg()['daily_budget'];
        if ($limit <= 0) {
            return ['allowed' => true, 'used' => 0, 'limit' => 0];
        }

        $store = $this->store();
        $key   = $store->getCacheKey('ai_chat:daily:' . date('Ymd'));
        try {
            /** @var array{0: int, 1: int} $r */
            $r = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->eval(self::DAILY_LUA, [$key, (string) $limit], 1));
        } catch (Throwable $e) {
            throw $this->unavailable($e);
        }

        return ['allowed' => (int) $r[0] === 1, 'used' => (int) $r[1], 'limit' => $limit];
    }

    /**
     * @return array{closed: bool, reason: string}
     *
     * @throws ApiException ai_chat_circuit_open
     */
    public function checkCircuit(): array
    {
        $cfg   = $this->cfg();
        $store = $this->store();
        $key   = $store->getCacheKey('ai_chat:circuit');
        try {
            /** @var array{0: int, 1: string} $r */
            $r = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->eval(self::CIRCUIT_CHECK_LUA, [$key, (string) time(), (string) max(1, (int) $cfg['circuit_fail_threshold'])], 1));
        } catch (Throwable $e) {
            throw $this->unavailable($e);
        }

        return ['closed' => (int) $r[0] === 1, 'reason' => (string) $r[1]];
    }

    /** 记一次计费外呼的结果（只记账，失败不抛）。 */
    public function recordLlmCall(bool $ok): void
    {
        $cfg   = $this->cfg();
        $store = $this->store();
        $key   = $store->getCacheKey('ai_chat:circuit');
        try {
            RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->eval(self::CIRCUIT_RECORD_LUA, [
                $key,
                $ok ? '1' : '0',
                (string) max(1, (int) $cfg['circuit_fail_threshold']),
                (string) time(),
                (string) max(30, (int) $cfg['circuit_hold_seconds']),
            ], 1));
        } catch (Throwable $e) {
            Log::warning('ai_chat.circuit_record_failed ' . $e->getMessage());
        }
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function sliding(string $name, int $window, int $limit): array
    {
        $store = $this->store();
        $key   = $store->getCacheKey($name);
        $now   = time();
        try {
            /** @var array{0: int, 1: int, 2: int} $r */
            $r = RawRedis::run($store, static fn (\Redis $redis): mixed => $redis->eval(self::SLIDING_LUA, [$key, (string) $now, (string) $window, (string) $limit, $now . ':' . bin2hex(random_bytes(4))], 1));
        } catch (Throwable $e) {
            throw $this->unavailable($e);
        }

        return [(int) $r[0] === 1, (int) $r[1]];
    }

    private function unavailable(Throwable $e): ApiException
    {
        Log::warning('ai_chat.limiter_unavailable ' . $e->getMessage());

        return new ApiException(ErrorCode::AiChatCircuitOpen);
    }

    /** @return array<string, mixed> */
    private function cfg(): array
    {
        return $this->configService->get('ai_search');
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
