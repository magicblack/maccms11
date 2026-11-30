<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use RuntimeException;
use Throwable;

/**
 * 资源快照所在的 Valkey 不可用（不可达、读超时、key 类型被污染返回 `false`）。读端据此退回本进程即时值并标 `degraded`，
 * 采样端据此只记日志、不重试。与 `MetricsUnavailableException` 同样刻意是异常而不是空数组：调用方必须分辨
 * 「确实没有节点」与「没读到」。
 */
final class ResourceStateUnavailableException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
