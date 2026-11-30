<?php

declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;

/**
 * 所选驱动不支持本次调用要求的能力：流式输出或工具调用。调用方应先查
 * `AiDriverRegistry::supportsStreaming()`/`supportsTools()` 降级；本异常是驱动层的兜底，在任何出站之前抛出。
 */
final class AiCapabilityUnsupportedException extends RuntimeException
{
    public function __construct(
        public readonly string $driver,
        public readonly string $capability,
    ) {
        parent::__construct('AI 驱动 ' . $driver . ' 不支持 ' . $capability);
    }
}
