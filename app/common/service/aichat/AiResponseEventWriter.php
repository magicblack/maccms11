<?php

declare(strict_types=1);

namespace app\common\service\aichat;

use app\common\service\sse\FrameSink;
use Closure;

/**
 * AI 找片流式响应的事件输出：每个事件一帧 `event: <type>` + `data: <JSON>`，JSON 里带 `type` 与递增的
 * `sequence_number`（参考站与 OpenAI Responses 同形）。帧经 `FrameSink`（生产 `EchoFrameSink` 逐帧 echo + flush，真流式）。
 * 每写一帧检查一次客户端是否已断开，断开即抛 {@see AiClientDisconnectedException}。
 */
final class AiResponseEventWriter
{
    private int $sequence = 0;

    /** @param Closure(): bool $aborted */
    public function __construct(
        private readonly FrameSink $sink,
        private readonly Closure $aborted,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws AiClientDisconnectedException
     */
    public function emit(string $type, array $data): void
    {
        $payload = ['type' => $type, 'sequence_number' => $this->sequence++] + $data;
        $this->sink->write('event: ' . $type . "\n" . 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n");
        if (($this->aborted)()) {
            throw new AiClientDisconnectedException();
        }
    }
}
