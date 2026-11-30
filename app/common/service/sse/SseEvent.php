<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * 一条 SSE 事件（阶段 9 任务包 9A）。`id` 全局单调递增（见
 * `EventPublisher::allocateId()`），跨频道共享同一个计数器——一次连接可以
 * 同时订阅多个频道，SSE 协议的 `Last-Event-ID` 是整条连接唯一的一个值，
 * 必须能跨频道比较大小，因此不能按频道各自从 1 起算。
 */
final class SseEvent
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly int $id,
        public readonly string $channel,
        public readonly string $type,
        public readonly array $data,
    ) {
    }
}
