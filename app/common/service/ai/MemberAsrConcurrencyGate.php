<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use think\Cache;
use think\cache\Driver;
use think\facade\Log;

/**
 * 会员语音转写在途并发闸门。
 *
 * `POST /api/ai/voice/transcriptions` 是同步接口：请求内把上传音频整个读进内存再转发上游。没有并发上限时，
 * 同一会员并发 N 个请求就是 N × `asr_max_bytes`（默认 10MB）常驻内存 + N 路上游连接——`asr_max_bytes`
 * 只限制单个请求，限不了并发总量。这里按**会员 id** 维护在途计数，超过 `config.ai.asr_concurrency`
 * 即 429 `ai_asr_busy`，且必须在读取音频之前拒绝（调用方把它放在 `file_get_contents()` 之前）。
 *
 * **存储**：Valkey 单条 Lua（`INCR` + 首次命中 `EXPIRE`，超限时回滚 `DECR`），无状态铁律（规范第一章）；
 * 不写节点本地磁盘。键在 `finally` 里 `DECR`，计数归零即删除；进程异常退出留下的键靠 TTL 自愈
 * （{@see self::KEY_TTL} 秒 > 上游总超时上限 120 秒）。
 *
 * **Valkey 不可用**：fail-closed 503 `dependency_unavailable` + `Retry-After: 3`，与
 * `AiBudgetGuard` 的既有口径一致——读不出计数时放行等于放开内存放大器。释放只记账，失败仅记日志。
 */
final class MemberAsrConcurrencyGate
{
    private const KEY_PREFIX = 'ai_asr:inflight:';

    /** 在途计数键 TTL（秒）：300 秒，长于 `timeout_seconds` 上限 120 秒，异常退出后自愈。 */
    private const KEY_TTL = 300;

    private const ACQUIRE_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
        end
        if count > tonumber(ARGV[1]) then
            redis.call('DECR', KEYS[1])
            return 0
        end
        return 1
        LUA;

    private const RELEASE_LUA = <<<'LUA'
        local count = redis.call('DECR', KEYS[1])
        if count <= 0 then
            redis.call('DEL', KEYS[1])
            return 0
        end
        return count
        LUA;

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 占一个在途名额；超限抛 429，Valkey 不可用抛 503。
     *
     * @throws ApiException ai_asr_busy（429）、dependency_unavailable（503）
     */
    public function acquire(int $userId): void
    {
        $limit = $this->limit();
        $key   = $this->key($userId);
        try {
            $ok = RawRedis::run($this->store(), static function (\Redis $redis) use ($key, $limit): int {
                $result = $redis->eval(self::ACQUIRE_LUA, [$key, (string) $limit, (string) self::KEY_TTL], 1);
                if ($result === false) {
                    throw new RedisCommandException('ASR 并发计数失败');
                }

                return (int) $result;
            });
        } catch (\Throwable $e) {
            Log::warning('ai.asr.concurrency_unavailable ' . $e->getMessage());

            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        if ((int) $ok !== 1) {
            throw new ApiException(ErrorCode::AiAsrBusy);
        }
    }

    /** 释放在途名额；失败只记日志（计数靠 TTL 自愈）。 */
    public function release(int $userId): void
    {
        $key = $this->key($userId);
        try {
            RawRedis::run($this->store(), static fn (\Redis $redis): mixed => $redis->eval(self::RELEASE_LUA, [$key], 1));
        } catch (\Throwable $e) {
            Log::warning('ai.asr.concurrency_release_failed ' . $e->getMessage());
        }
    }

    /** 当前在途数（只读，供测试与观测）。 */
    public function current(int $userId): int
    {
        try {
            $key   = $this->key($userId);
            $value = RawRedis::run($this->store(), static fn (\Redis $redis): mixed => $redis->get($key));
        } catch (\Throwable) {
            return -1;
        }

        return (int) ($value === false ? 0 : $value);
    }

    private function key(int $userId): string
    {
        return $this->store()->getCacheKey(self::KEY_PREFIX . $userId);
    }

    private function limit(): int
    {
        return max(1, min(20, (int) ($this->configService->get('ai')['asr_concurrency'] ?? 2)));
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
