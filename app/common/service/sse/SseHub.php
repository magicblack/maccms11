<?php

declare(strict_types=1);

namespace app\common\service\sse;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\Clock;
use think\facade\Db;
use think\facade\Log;
use think\Response;

/**
 * 一条 `GET /api/sse/stream` 连接的完整生命周期（阶段 9 任务包 9A，计划
 * 正文「核心服务」）：频道鉴权 → 占连接槽位 → 续传补发 → 归还 DB 连接
 * → 实时循环（事件/心跳/存活上限）→ 释放槽位。独立审核 P2-1：进入
 * `loop()` 前显式 `Db::connect()->close()`，避免 config 缓存未命中打开的
 * MySQL 连接在整个长连接期间白占连接池名额（`loop()` 循环体内没有任何
 * DB 查询）。
 *
 * 本类不持有任何跨请求状态——`stream()` 每次调用都是一次独立请求的完整
 * 处理，方法返回后这个实例即可丢弃。两个 `SseHub` 实例互不知道对方存在，
 * 只能通过 Valkey（`EventWindow`/Pub/Sub/`SseConnectionLimiter`）间接看到
 * 彼此发布的事件——这正是「事件不得只存在单节点进程内存里」这条硬性要求
 * 的落点，也是本类可以有意义地被 new 两次来模拟"两个节点"的原因。
 */
final class SseHub
{
    private const HEARTBEAT_FRAME = ": hb\n\n";

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly EventWindow $window,
        private readonly SubscriptionSourceFactory $sourceFactory,
        private readonly SseConnectionLimiter $limiter,
        private readonly Clock $clock,
        private readonly FrameSink $sink,
        private readonly ConfigService $configService,
        // 不给默认值：think 容器遇到「有默认值且未绑定」的类参数会直接用默认值，不会自动注入（Container::getObjectParam()）
        private readonly SseWorkerPoolCap $poolCap,
    ) {
    }

    /**
     * 业务侧发布事件的便捷入口，直接转发给 `EventPublisher`（`SseHub` 不
     * 重复实现发布逻辑，只是让"一个 Hub 实例既能发布也能订阅"这件事在调用
     * 方看来更直观——见类文档"两个 Hub 实例模拟两个节点"）。
     *
     * @param array<string, mixed> $data
     */
    public function publish(string $channel, string $eventType, array $data): SseEvent
    {
        return $this->eventPublisher->publish($channel, $eventType, $data);
    }

    /**
     * @param array<int, string> $channels 已经 trim/去重过的频道名列表
     *
     * @throws ApiException validation_failed(422) / forbidden(403) /
     *                       sse_disabled(403) / sse_connection_limit_exceeded(503)
     */
    public function stream(array $channels, ?int $currentUserId, ?int $lastEventId, string $traceId): Response
    {
        $config = $this->configService->get('sse');

        if ($config['enabled'] !== true) {
            throw new ApiException(ErrorCode::SseDisabled);
        }

        $this->authorizeChannels($channels, $currentUserId);

        $maxConnections = (int) $config['max_connections'];
        // ：fpm 下再按所在进程池能挂的连接数收紧，见 SseWorkerPoolCap
        $poolCap = $this->poolCap->limit();
        if ($poolCap !== null) {
            $maxConnections = min($maxConnections, $poolCap);
        }
        $heartbeatSec   = (int) $config['heartbeat_sec'];
        $maxLifetimeSec = (int) $config['max_lifetime_sec'];
        // 租约时长：心跳的 3 倍——只要心跳还在正常发送就不会提前到期；进程
        // 异常中断时最多 3 个心跳间隔后槽位自动回收（见 SseConnectionLimiter
        // 类文档）。
        $leaseTtlSec = max($heartbeatSec * 3, 30);

        $connectionId = bin2hex(random_bytes(16));
        $now          = $this->clock->now();

        if (!$this->limiter->acquire($connectionId, $leaseTtlSec, $now, $maxConnections)) {
            throw new ApiException(ErrorCode::SseConnectionLimitExceeded);
        }

        $headers = [
            'Content-Type'      => 'text/event-stream; charset=utf-8',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'X-Trace-Id'        => $traceId,
        ];

        $started = false;
        try {
            $frames = $lastEventId === null ? [] : $this->replayFrames($channels, $lastEventId);
            $this->sink->start(200, $headers);
            $started = true;
            foreach ($frames as $frame) {
                $this->sink->write($frame);
            }

            // 独立审核 P2-1：`configService->get('sse')` 在 config 缓存未命中
            // 时会经 `ConfigService::buildScope()` 查一次 `config` 表，开一条
            // MySQL 连接；`loop()` 最长会挂 `max_lifetime_sec` 秒，循环体内
            // 没有任何 DB 查询（已确认），继续攥着这条连接等于长连接期间白占
            // 一个连接池名额。进入 loop() 前显式归还——`Db::connect()->close()`
            // 是懒连接语义（think-orm `PDOConnection`），如果这次请求从未真的
            // 打开过 MySQL 连接（config 缓存命中），这里只是把一个还没连接的
            // Connection 对象再置空一次，不会反过来触发新连接。
            Db::connect()->close();

            $this->loop($channels, $connectionId, $leaseTtlSec, $heartbeatSec, $maxLifetimeSec);
        } catch (ApiException $exception) {
            if (!$started || $exception->code() !== ErrorCode::DependencyUnavailable) {
                throw $exception;
            }
            Log::warning('SSE 依赖故障，结束已建立的事件流：' . $exception->getMessage());
        } finally {
            try {
                $this->limiter->release($connectionId);
            } catch (ApiException $exception) {
                if ($exception->code() !== ErrorCode::DependencyUnavailable) {
                    throw $exception;
                }
                Log::warning('SSE 槽位释放失败，等待租约到期：' . $exception->getMessage());
            }
        }

        return Response::create($this->sink->body(), 'html', 200)->header($headers);
    }

    /**
     * @param array<int, string> $channels
     *
     * @return list<string>
     */
    private function replayFrames(array $channels, int $lastEventId): array
    {
        $frames = [];
        foreach ($channels as $channel) {
            $result = $this->window->since($channel, $lastEventId);

            foreach ($result->events as $event) {
                $frames[] = $this->frame($event);
            }

            if ($result->resyncRequired) {
                $markerId = $result->events === [] ? $lastEventId : $result->events[array_key_last($result->events)]->id;
                $frames[] = $this->frame(new SseEvent($markerId, $channel, SseRegistry::EVENT_TYPE_RESYNC_REQUIRED, ['channel' => $channel]));
            }
        }

        return $frames;
    }

    /**
     * @param array<int, string> $channels
     */
    private function loop(array $channels, string $connectionId, int $leaseTtlSec, int $heartbeatSec, int $maxLifetimeSec): void
    {
        $source = $this->sourceFactory->open($channels);

        $start        = $this->clock->now();
        $lastActivity = $start;

        try {
            while (true) {
                $now = $this->clock->now();

                if ($now - $start >= $maxLifetimeSec) {
                    break;
                }

                if (connection_aborted()) {
                    break;
                }

                $events = $source->poll((float) $heartbeatSec);
                if ($events === null) {
                    break;
                }

                if ($events !== []) {
                    foreach ($events as $event) {
                        $this->sink->write($this->frame($event));
                    }
                    $lastActivity = $this->clock->now();
                } elseif ($this->clock->now() - $lastActivity >= $heartbeatSec) {
                    $this->sink->write(self::HEARTBEAT_FRAME);
                    $lastActivity = $this->clock->now();
                }

                $this->limiter->renew($connectionId, $leaseTtlSec, $this->clock->now());
            }
        } finally {
            $source->close();
        }
    }

    /**
     * @param array<int, string> $channels
     *
     * @throws ApiException validation_failed(422) / forbidden(403)
     */
    private function authorizeChannels(array $channels, ?int $currentUserId): void
    {
        if ($channels === [] || count($channels) > SseRegistry::MAX_CHANNELS_PER_CONNECTION) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        foreach ($channels as $channel) {
            if (!SseRegistry::isValidChannelFormat($channel)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (SseRegistry::isPersonalChannel($channel)) {
                $ownerId = SseRegistry::personalChannelOwnerId($channel);
                if ($currentUserId === null || $ownerId !== $currentUserId) {
                    throw new ApiException(ErrorCode::Forbidden);
                }
            }
        }
    }

    private function frame(SseEvent $event): string
    {
        $data = json_encode($event->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return sprintf("id: %d\nevent: %s\ndata: %s\n\n", $event->id, $event->type, $data);
    }
}
