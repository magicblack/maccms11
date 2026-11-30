<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * `EventWindow::since()` 的返回值：窗口内比 `Last-Event-ID` 新的事件，以及
 * 是否存在已经滚出窗口、追不回来的区间（`resyncRequired`，见 `EventWindow`
 * 类文档）。
 */
final class SseReplayResult
{
    /**
     * @param array<int, SseEvent> $events 按 id 升序
     */
    public function __construct(
        public readonly array $events,
        public readonly bool $resyncRequired,
    ) {
    }
}
