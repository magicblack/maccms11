<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * 单条 SSE 连接的事件订阅源（阶段 9 任务包 9A，硬性要求 3「必须可测」）。
 * `SseHub::stream()` 的主循环把"等下一批事件"这个动作抽成这个接口，测试
 * 注入有限轮次的假实现（见 tests 目录 `ScriptedSubscriptionSource`），生产
 * 走 `ValkeySubscriptionSource`（Valkey Pub/Sub）。
 *
 * `poll()` 每次最多阻塞 `$timeoutSec` 秒：
 * - 期间收到事件：返回非空数组（可能不止一条）。
 * - 超时、期间没有任何事件：返回空数组（`SseHub` 据此判断是否该发心跳帧）。
 * - 底层订阅已经终止、不会再有任何事件（连接断开且不可恢复、或测试的假
 *   实现按脚本走到了末尾）：返回 `null`，`SseHub` 据此结束这次响应（SSE
 *   客户端按规范自动重连）。
 */
interface SubscriptionSource
{
    /**
     * @return array<int, SseEvent>|null
     */
    public function poll(float $timeoutSec): ?array;

    public function close(): void;
}
