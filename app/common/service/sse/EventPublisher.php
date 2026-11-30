<?php

declare(strict_types=1);

namespace app\common\service\sse;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\ConfigService;
use InvalidArgumentException;
use RedisException;
use think\Cache;

/**
 * 业务侧发布 SSE 事件的唯一入口（阶段 9 任务包 9A，计划正文「核心服务」）。
 * 后续任务包（9D 弹幕/聊天室、9E 关注/私信）一律调用本类的 `publish()`，
 * 不直接碰 Valkey Pub/Sub——保证事件 id 分配、窗口写入、扇出三步永远一起
 * 发生，不会出现"发布了但没进窗口"或"进了窗口但没广播"的半写状态。
 *
 * 三步都完成后才返回：
 * 1. 从 `sse:seq` 原子 `INCR` 分配全局单调 id（不用时间戳——并发下多个
 *    请求可能拿到相同的毫秒时间戳，时间戳不能保证严格单调，`INCR` 由
 *    Valkey 单线程执行，天然互斥）。
 * 2. 写入 `EventWindow`（供断线重连按 `Last-Event-ID` 续传补发）。
 * 3. `PUBLISH` 到 Valkey，由订阅了该频道的各节点实时推给自己持有的连接
 *    （`SseHub`/`SubscriptionSource` 消费端）。
 *
 * 频道名/事件类型必须先过 `SseRegistry` 白名单——这里的调用方是本站内部
 * 业务代码（不是直接的用户输入），格式不对判定为编程错误，抛
 * `InvalidArgumentException` 而不是 `ApiException`（那是给"用户输入不合法"
 * 用的，见 `SseHub::authorizeChannels()` 对订阅方输入的校验）。
 */
final class EventPublisher
{
    private const SEQ_KEY       = 'sse:seq';
    private const PUBSUB_PREFIX = 'sse:chan:';

    public function __construct(
        private readonly Cache $cache,
        private readonly EventWindow $window,
        private readonly ConfigService $configService,
        private readonly HookDispatcher $hookDispatcher,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function publish(string $channel, string $eventType, array $data): SseEvent
    {
        if (!SseRegistry::isValidChannelFormat($channel)) {
            throw new InvalidArgumentException('invalid sse channel: ' . $channel);
        }

        if (!SseRegistry::isValidEventType($eventType)) {
            throw new InvalidArgumentException('invalid sse event type: ' . $eventType);
        }

        // 钩子点"SSE 事件发布前"（阶段 18「插件体系」计划任务包 18A，
        // 埋在这里而不是 `SseHub::publish()`——本类文档已经写明这是
        // "业务侧发布 SSE 事件的唯一入口"，`SseHub::publish()` 只是一层
        // 极少被用到的转发壳，生产代码目前没有任何调用点经过它，埋在那里
        // 会漏掉全部真实业务发布路径）。插件只能通过 `data` 改写事件体，
        // 或整体返回 `false` 丢弃这次事件（丢弃时跳过重放窗口与实际
        // 广播，但仍然消耗一个单调 id、仍然返回一个 `SseEvent` 对象——
        // 调用方目前都不消费返回值，这样处理不影响任何既有调用点）。
        $hookResult = $this->hookDispatcher->filter(PluginRegistry::HOOK_SSE_BEFORE_PUBLISH, [
            'channel'    => $channel,
            'event_type' => $eventType,
            'data'       => $data,
        ]);
        $discarded = $hookResult === false;
        if (!$discarded && is_array($hookResult['data'] ?? null)) {
            $data = $hookResult['data'];
        }

        $event = new SseEvent($this->allocateId(), $channel, $eventType, $data);

        if ($discarded) {
            return $event;
        }

        $config = $this->configService->get('sse');
        $this->window->append($event, (int) $config['window_size'], (int) $config['window_ttl_sec']);

        $payload = json_encode([
            'id'      => $event->id,
            'channel' => $event->channel,
            'type'    => $event->type,
            'data'    => $event->data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $store = $this->store();
            RawRedis::run($store, function (\Redis $handler) use ($channel, $payload): void {
                if ($handler->publish(self::pubsubChannel($channel), $payload) === false) {
                    throw new RedisCommandException('SSE 事件广播失败');
                }
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        return $event;
    }

    /**
     * Valkey Pub/Sub 实际使用的频道名——业务频道名前加固定前缀，与普通缓存
     * key 的命名空间区分开（`PUBLISH`/`SUBSCRIBE` 的频道参数与
     * `Cache::store('redis')` 的 key 前缀是两套独立机制，不能假定后者的
     * `cmsai:` 前缀会自动套用到前者上，这里显式统一处理，发布/订阅两侧
     * 共用同一个静态方法，不会出现两边各自拼前缀却拼错导致收不到消息）。
     */
    public static function pubsubChannel(string $channel): string
    {
        return self::PUBSUB_PREFIX . $channel;
    }

    private function allocateId(): int
    {
        try {
            $store = $this->store();
            $key   = $store->getCacheKey(self::SEQ_KEY);

            return RawRedis::run($store, function (\Redis $handler) use ($key): int {
                $id = $handler->incr($key);
                if ($id === false) {
                    throw new RedisCommandException('SSE 事件编号分配失败');
                }

                return (int) $id;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
