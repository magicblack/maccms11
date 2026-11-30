<?php

declare(strict_types=1);

namespace app\common\service\sse;

use Redis;
use RedisException;

/**
 * `SubscriptionSource` 的生产实现：一条独立的 Valkey 连接，`SUBSCRIBE`
 * 本次连接订阅的全部频道（阶段 9 任务包 9A，计划正文「扇出用 Valkey
 * Pub/Sub」）。必须是独立连接——phpredis 的 `subscribe()` 会让连接进入
 * 订阅态直到 `unsubscribe()`，不能跟 `EventPublisher`/`EventWindow`/
 * `SseConnectionLimiter` 共用 `Cache::store('redis')` 的那个共享连接。
 *
 * phpredis 的 `subscribe()` 是阻塞调用，只有收到消息或连接异常才会返回；
 * 要实现"最多等 `$timeoutSec` 秒"的 `poll()` 语义，靠 `OPT_READ_TIMEOUT`：
 * 超时无消息时底层 socket 读超时，phpredis 抛 `RedisException`，这里按
 * "这次 poll 没有事件"处理（返回空数组），下次 `poll()` 惰性重新连接+
 * 订阅。真正的网络错误也会走同一条异常路径，无法区分"只是超时"还是"连接
 * 真的断了"——统一按"重新连接"处理，代价是超时后每次 `poll()` 都要重新
 * `SUBSCRIBE` 一次，用一次额外的往返换取实现简单，验收标准的自动化测试
 * 全部走假实现（见 `SubscriptionSource` 接口文档），不依赖这条生产路径的
 * 真实网络时延，本任务包接受这个取舍。
 *
 * 每次只收集一条消息就主动 `unsubscribe()` 让 `subscribe()` 提前返回——
 * 不在回调里攒多条再返回，避免消息持续高频到达时 `poll()` 迟迟不返回，
 * `SseHub` 的心跳/存活上限检查就推进不了。
 */
final class ValkeySubscriptionSource implements SubscriptionSource
{
    private ?Redis $redis = null;

    /**
     * @param array<int, string> $channels 已经是业务频道名（未加 Pub/Sub 前缀）
     */
    public function __construct(
        private readonly array $channels,
        private readonly string $host,
        private readonly int $port,
        private readonly string $password,
    ) {
    }

    public function poll(float $timeoutSec): ?array
    {
        try {
            $redis = $this->connection();
        } catch (RedisException) {
            return null;
        }

        $redis->setOption(Redis::OPT_READ_TIMEOUT, (string) max($timeoutSec, 0.001));

        /** @var array<int, SseEvent> $collected */
        $collected  = [];
        $pubsubChan = array_map(EventPublisher::pubsubChannel(...), $this->channels);

        try {
            $redis->subscribe($pubsubChan, function (Redis $redis, string $channel, string $message) use (&$collected, $pubsubChan): void {
                $decoded = json_decode($message, true);
                if (is_array($decoded) && isset($decoded['id'], $decoded['channel'], $decoded['type'], $decoded['data'])) {
                    $collected[] = new SseEvent((int) $decoded['id'], (string) $decoded['channel'], (string) $decoded['type'], (array) $decoded['data']);
                }

                // 收到一条就退订，让阻塞的 subscribe() 立刻返回——见类文档。
                $redis->unsubscribe($pubsubChan);
            });
        } catch (RedisException) {
            // 读超时或连接异常：断开重连留给下次 poll()，这次按"无事件"处理。
            $this->close();

            return [];
        }

        return $collected;
    }

    public function close(): void
    {
        if ($this->redis === null) {
            return;
        }

        try {
            $this->redis->close();
        } catch (RedisException) {
            // 已经断开的连接调用 close() 可能抛异常，忽略——本来就是要关它。
        }

        $this->redis = null;
    }

    private function connection(): Redis
    {
        if ($this->redis !== null) {
            return $this->redis;
        }

        $redis = new Redis();
        $redis->connect($this->host, $this->port, 3);
        if ($this->password !== '') {
            $redis->auth($this->password);
        }

        $this->redis = $redis;

        return $redis;
    }
}
